<?php

namespace App\Http\Controllers;

use App\Models\Pembayaran;
use App\Services\PesananClient;
use App\Support\Problem;
use App\Services\EventPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PembayaranController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['sometimes', Rule::in(['menunggu_konfirmasi', 'dikonfirmasi', 'dibatalkan'])],
        ]);

        $query = Pembayaran::query()->orderBy('created_at');
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        return response()->json([
            'data' => $query->get()->map(fn ($p) => $this->bentuk($p))->all(),
        ]);
    }

    public function store(Request $request, PesananClient $pesanan): JsonResponse
    {
        $data = $request->validate([
            'pesanan_id' => ['required', 'uuid'],
            'nominal' => ['required', 'integer', 'min:1'],
            'metode' => ['required', Rule::in(['transfer_bank'])],
        ]);

        $dataPesanan = $pesanan->ambil($data['pesanan_id']);

        if ($dataPesanan === null) {
            return Problem::tidakDitemukan($request, 'Pesanan tidak ditemukan',
                "Tidak ada pesanan dengan id {$data['pesanan_id']}.");
        }


        if (in_array($dataPesanan['status'] ?? null, ['dibatalkan', 'kedaluwarsa'], true)) {
            return Problem::konflik(
                $request,
                'pesanan-tidak-aktif',
                'Pesanan tidak aktif',
                'Pesanan yang dibatalkan atau kedaluwarsa tidak dapat dibayar.'
            );
        }

        if (($dataPesanan['dibuat_oleh'] ?? null) === 'toko-online') {
            return Problem::konflik($request, 'gunakan-transfer-online', 'Gunakan transfer online', 'Pilih rekening melalui checkout atau admin.');
        }
        if (isset($dataPesanan['total']) && (int)$dataPesanan['total'] !== (int)$data['nominal']) {
            return Problem::buat($request, 'nominal-salah', 'Nominal salah', 422, 'Nominal harus sama dengan total pesanan.');
        }
        if (Pembayaran::where('pesanan_id', $data['pesanan_id'])->exists()) {
            return Problem::konflik($request, 'pembayaran-sudah-ada', 'Pembayaran sudah ada',
                'Pesanan ini sudah memiliki pembayaran.');
        }

        $pembayaran = Pembayaran::create($data + ['status' => 'menunggu_konfirmasi']);

        return response()->json($this->bentuk($pembayaran), 201)
            ->header('Location', url("/api/v1/pembayaran/{$pembayaran->id}"));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $pembayaran = Pembayaran::find($id);

        if ($pembayaran === null) {
            return Problem::tidakDitemukan($request, 'Pembayaran tidak ditemukan',
                "Tidak ada pembayaran dengan id {$id}.");
        }

        return response()->json($this->bentuk($pembayaran));
    }

    public function konfirmasi(Request $request, string $id, PesananClient $pesanan, EventPublisher $publisher): JsonResponse
    {
        $pembayaran = Pembayaran::find($id);
        if ($pembayaran === null) {
            return Problem::tidakDitemukan($request, 'Pembayaran tidak ditemukan',
                "Tidak ada pembayaran dengan id {$id}.");
        }

        $data = $request->validate([
            'nominal_diterima' => ['required', 'integer', 'min:1'],
            'catatan' => ['nullable', 'string', 'max:255'],
        ]);

        if ($pembayaran->status === 'dikonfirmasi') {
            return Problem::konflik($request, 'sudah-dikonfirmasi', 'Pembayaran sudah dikonfirmasi',
                'Pembayaran ini sudah dikonfirmasi dan tidak dapat dikonfirmasi lagi.');
        }

        if ($pembayaran->status === 'dibatalkan') {
            return Problem::konflik($request, 'pembayaran-dibatalkan', 'Pembayaran dibatalkan', 'Pembayaran tidak dapat dikonfirmasi.');
        }

        if ((int) $data['nominal_diterima'] !== $pembayaran->nominal) {
            return Problem::buat($request, 'validasi-gagal', 'Data tidak valid', 422,
                'Nominal yang diterima tidak sama dengan nominal pesanan.',
                ['errors' => [[
                    'field' => 'nominal_diterima',
                    'pesan' => "Harus sama dengan nominal pembayaran ({$pembayaran->nominal}).",
                ]]]);
        }

        $dataPesanan = $pesanan->ambil($pembayaran->pesanan_id);
        if ($dataPesanan === null) {
            return Problem::tidakDitemukan($request, 'Pesanan tidak ditemukan',
                "Tidak ada pesanan dengan id {$pembayaran->pesanan_id}.");
        }


        if (in_array($dataPesanan['status'] ?? null, ['dibatalkan', 'kedaluwarsa'], true)) {
            return Problem::konflik(
                $request,
                'pesanan-tidak-aktif',
                'Pesanan tidak aktif',
                'Pesanan yang dibatalkan atau kedaluwarsa tidak dapat dibayar.'
            );
        }

        $item = collect($dataPesanan['item'] ?? [])
            ->map(fn ($i) => ['barang_id' => $i['barang_id'], 'jumlah' => (int) $i['jumlah']])
            ->values()
            ->all();

        if ($item === []) {
            return Problem::buat($request, 'pesanan-tanpa-item', 'Pesanan tidak berisi barang', 422,
                'Pesanan harus memiliki minimal satu barang agar pembayaran dapat dikonfirmasi.');
        }

        if (($dataPesanan['dibuat_oleh'] ?? null) === 'toko-online') {
            if (($dataPesanan['status'] ?? null) !== 'menunggu_pembayaran' || !$pembayaran->rekening_snapshot || (int)($dataPesanan['total'] ?? 0) !== $pembayaran->nominal) {
                return Problem::konflik($request, 'transfer-invalid', 'Transfer tidak dapat dikonfirmasi', 'Periksa rekening, status, dan total pesanan.');
            }
            $eventId = DB::transaction(function () use ($pembayaran,$item,$pesanan) {
                DB::select('select pg_advisory_xact_lock(hashtext(?))',[$pembayaran->pesanan_id]);
                $p = Pembayaran::whereKey($pembayaran->id)->lockForUpdate()->firstOrFail();
                if ($p->status !== 'menunggu_konfirmasi') return null;
                $terkini=$pesanan->ambil($p->pesanan_id);
                if (($terkini['status'] ?? null) !== 'menunggu_pembayaran' || (int)($terkini['total'] ?? 0) !== $p->nominal) return null;
                $waktu = now(); $event = (string) Str::uuid();
                $p->update(['status'=>'dikonfirmasi','dikonfirmasi_pada'=>$waktu]);
                $payload = ['event_id'=>$event,'nama_event'=>'PembayaranDikonfirmasi','versi'=>1,'waktu_terjadi'=>$waktu->toIso8601ZuluString(),'data'=>['pembayaran_id'=>$p->id,'pesanan_id'=>$p->pesanan_id,'nominal'=>$p->nominal,'item'=>$item,'sumber'=>'toko-online']];
                DB::table('outbox_transfer')->insert(['id'=>$event,'payload'=>json_encode($payload,JSON_THROW_ON_ERROR),'created_at'=>$waktu,'updated_at'=>$waktu]);
                return $event;
            });
            if (!$eventId) return Problem::konflik($request,'sudah-dikonfirmasi','Pembayaran sudah dikonfirmasi','Pembayaran sudah diproses atau pesanan tidak aktif.');
            try { app(\App\Services\OutboxTransfer::class)->kirim($publisher,$eventId); } catch (\Throwable $e) { report($e); }
            return response()->json($this->bentuk($pembayaran->fresh()));
        }

        $waktu = now();

        DB::transaction(function () use ($pembayaran, $publisher, $item, $waktu) {
            $pembayaran->update(['status' => 'dikonfirmasi', 'dikonfirmasi_pada' => $waktu]);

            $publisher->publish('pembayaran.dikonfirmasi', [
                'event_id' => (string) Str::uuid(),
                'nama_event' => 'PembayaranDikonfirmasi',
                'versi' => 1,
                'waktu_terjadi' => $waktu->toIso8601ZuluString(),
                'data' => [
                    'pembayaran_id' => $pembayaran->id,
                    'pesanan_id' => $pembayaran->pesanan_id,
                    'nominal' => $pembayaran->nominal,
                    'item' => $item,
                ],
            ]);
        });

        return response()->json($this->bentuk($pembayaran->fresh()));
    }

    private function bentuk(Pembayaran $p): array
    {
        return [
            'id' => $p->id,
            'pesanan_id' => $p->pesanan_id,
            'nominal' => $p->nominal,
            'metode' => $p->metode,
            'rekening' => $p->rekening_snapshot,
            'status' => $p->status,
            'dibuat_pada' => $p->created_at->toIso8601ZuluString(),
            'dikonfirmasi_pada' => $p->dikonfirmasi_pada?->toIso8601ZuluString(),
        ];
    }
}
