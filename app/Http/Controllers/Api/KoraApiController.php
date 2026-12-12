<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCreatorRequest;
use App\Http\Requests\StoreProductRequest;
use App\Http\Requests\StoreSendSampleRequest;
use App\Models\Creator;
use App\Models\Product;
use App\Models\SendSample;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Pintu masuk KORA (creator agent) untuk mengisi menu Kreator dan Kirim Sampel.
 * Aturan validasinya sama dengan form dashboard; pelakunya selalu akun KORA (config kora.user_id).
 * Dijaga middleware kora.token. Idempoten: mengirim data yang sama dua kali tidak membuat baris ganda.
 */
class KoraApiController extends Controller
{
    /** Cari atau buat kreator. Kreator yang sudah ada (diinput tim) tidak pernah diubah. */
    public function kreator(Request $request): JsonResponse
    {
        $input = $request->all();
        if (isset($input['username'])) {
            $input['username'] = Creator::normalizeUsername((string) $input['username']);
        }

        // Aturan form kreator, minus "unik": kreator yang sudah ada dikembalikan apa adanya.
        $aturan = Arr::except((new StoreCreatorRequest())->rules(), ['username', 'top_creator']);
        $aturan['username'] = ['required', 'string', 'max:150', 'regex:/^[a-z0-9._]+$/'];
        // Form mewajibkan kategori; API tetap menerima tanpa kategori supaya KORA versi lama tidak tertolak.
        $aturan['categories'] = ['nullable', 'array', 'max:5'];

        $v = Validator::make($input, $aturan);
        if ($v->fails()) {
            return response()->json(['message' => 'Data kreator tidak valid.', 'errors' => $v->errors()], 422);
        }
        $data = $v->validated();

        $ada = Creator::where('username', $data['username'])->first();
        if ($ada) {
            return response()->json(['id' => $ada->id, 'created' => false, 'is_blocked' => (bool) $ada->is_blocked]);
        }

        $creator = DB::transaction(function () use ($data) {
            $baris = Arr::except($data, ['ages', 'categories', 'contentstyles']);
            $baris['user_id'] = config('kora.user_id');
            $baris['top_creator'] = 0;

            $creator = Creator::create($baris);
            $creator->ages()->sync($data['ages'] ?? []);
            $creator->categories()->sync($data['categories'] ?? []);
            $creator->contentStyles()->sync($data['contentstyles'] ?? []);

            return $creator;
        });

        return response()->json(['id' => $creator->id, 'created' => true, 'is_blocked' => false], 201);
    }

    /**
     * Isi konten style kreator buatan KORA yang masih kosong (hasil KORA menonton 3 video kreator).
     * Kreator tim tidak disentuh; konten style yang sudah diisi tidak ditimpa, kecuali KORA menyebut isi lamanya
     * (`sebelumnya`) dan isi sekarang masih persis sama = belum diedit tim, jadi tebakan KORA sendiri boleh diganti.
     */
    public function kontenStyleKreator(Request $request, Creator $creator): JsonResponse
    {
        if ((int) $creator->user_id !== (int) config('kora.user_id')) {
            return response()->json(['message' => 'Kreator ini bukan buatan KORA.'], 403);
        }

        $aturan = Arr::only((new StoreCreatorRequest())->rules(), ['contentstyles', 'contentstyles.*']);
        $aturan['contentstyles'] = ['required', 'array', 'min:1', 'max:9'];
        $aturan['sebelumnya'] = ['sometimes', 'array', 'max:9'];
        $aturan['sebelumnya.*'] = ['integer'];
        $v = Validator::make($request->all(), $aturan);
        if ($v->fails()) {
            return response()->json(['message' => 'Data konten style tidak valid.', 'errors' => $v->errors()], 422);
        }
        $data = $v->validated();

        $sekarang = $creator->contentStyles()->pluck('contentstyles.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        if ($sekarang) {
            $lama = collect($data['sebelumnya'] ?? [])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if (! $lama || $lama !== $sekarang) {
                return response()->json(['id' => $creator->id, 'updated' => false]);
            }
        }
        $creator->contentStyles()->sync(array_values(array_unique($data['contentstyles'])));

        return response()->json(['id' => $creator->id, 'updated' => true]);
    }

    /**
     * Isi nomor WA kreator yang dikirim kreator di chat TikTok (setelah KORA meminta no WA).
     * Hanya mengisi yang masih kosong: nomor / nama WA yang sudah ada (diisi tim) tidak pernah ditimpa.
     */
    public function waKreator(Request $request, Creator $creator): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'nomerwa' => ['required', 'string', 'max:150', 'regex:/^[0-9+ ]{8,20}$/'],
            'namawa' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);
        if ($v->fails()) {
            return response()->json(['message' => 'Data WA tidak valid.', 'errors' => $v->errors()], 422);
        }
        $data = $v->validated();

        $ubah = [];
        if (blank($creator->nomerwa)) {
            $ubah['nomerwa'] = $data['nomerwa'];
        }
        if (! blank($data['namawa'] ?? null) && blank($creator->namawa)) {
            $ubah['namawa'] = $data['namawa'];
        }
        if ($ubah) {
            $creator->update($ubah);
        }

        return response()->json(['id' => $creator->id, 'updated' => (bool) $ubah, 'nomerwa' => $creator->nomerwa]);
    }

    /** Buat baris Kirim Sampel atas nama KORA. Kreator+toko+produk+tanggal deal yang sama dikembalikan, tidak digandakan.
     *  Toko ikut dicek: produk (SKU) yang sama bisa dijual di beberapa toko, dan tiap toko mengirim sampelnya sendiri. */
    public function kirimSampel(Request $request): JsonResponse
    {
        $aturan = Arr::except((new StoreSendSampleRequest())->rules(), ['pic', 'approve']);
        $aturan['status_chat'] = ['nullable', 'integer', 'in:0,1'];
        $aturan['tanggal_dichat'] = ['nullable', 'date'];

        $v = Validator::make($request->all(), $aturan);
        if ($v->fails()) {
            return response()->json(['message' => 'Data kirim sampel tidak valid.', 'errors' => $v->errors()], 422);
        }
        $data = $v->validated();

        $ada = SendSample::where('creator_id', $data['creator_id'])
            ->where('store_id', $data['store_id'])
            ->where('product_id', $data['product_id'])
            ->whereDate('deal_date', $data['deal_date'])
            ->first();
        if ($ada) {
            return response()->json(['id' => $ada->id, 'created' => false]);
        }

        $kora = config('kora.user_id');
        $data['pic'] = $kora;
        $data['approve'] = $kora;
        // Sama dengan form dashboard (KirimSampelController::store): estimasi sampai = kirim + 7 hari.
        $data['estimasi_sampai'] = Carbon::parse($data['tanggal_kirim'])->addDays(7)->format('Y-m-d');
        $data['perjanjian_livestream'] = $data['perjanjian_livestream'] ?? 0;

        $baris = SendSample::create($data);

        return response()->json(['id' => $baris->id, 'created' => true], 201);
    }

    /**
     * Tambah produk (SKU varian) yang belum ada di menu Produk, atas perintah tim lewat KORA.
     * Aturannya sama dengan form Produk. SKU yang sudah terdaftar dikembalikan apa adanya: harga / SKU utama
     * isian tim tidak pernah ditimpa, jadi mengirim ulang tidak membuat baris ganda.
     */
    public function produk(Request $request): JsonResponse
    {
        $input = $request->all();
        foreach (['sku_utama', 'sku'] as $k) {
            if (isset($input[$k]) && is_string($input[$k])) {
                $input[$k] = trim($input[$k]);
            }
        }
        $aturan = (new StoreProductRequest())->rules();
        $aturan['sku'] = array_values(array_filter($aturan['sku'], fn ($r) => ! (is_string($r) && str_starts_with($r, 'unique:'))));

        $v = Validator::make($input, $aturan);
        if ($v->fails()) {
            return response()->json(['message' => 'Data produk tidak valid.', 'errors' => $v->errors()], 422);
        }
        $data = $v->validated();

        $ada = Product::where('sku', $data['sku'])->first();
        if ($ada) {
            return response()->json(['id' => $ada->id, 'created' => false, 'sku_utama' => $ada->sku_utama,
                                     'harga' => (float) $ada->harga]);
        }

        $produk = Product::create(Arr::only($data, ['sku_utama', 'sku', 'harga']));
        Cache::forget('dropdown_skus'); // sama dengan ProductController: dropdown SKU Kirim Sampel ikut segar
        Log::info('KORA menambah produk', ['id' => $produk->id, 'sku' => $produk->sku, 'sku_utama' => $produk->sku_utama,
                                            'harga' => $produk->harga]);

        return response()->json(['id' => $produk->id, 'created' => true], 201);
    }

    /** Lengkapi baris buatan KORA yang datanya menyusul (ID pesanan, tanggal terima, video, chat). Baris tim tidak boleh disentuh. */
    public function perbaruiKirimSampel(Request $request, SendSample $sendSample): JsonResponse
    {
        if ((int) $sendSample->pic !== (int) config('kora.user_id')) {
            return response()->json(['message' => 'Baris ini bukan buatan KORA.'], 403);
        }

        $v = Validator::make($request->all(), [
            'id_pesanan' => ['sometimes', 'nullable', 'string', 'max:255'],
            'tanggal_aktual' => ['sometimes', 'nullable', 'date'],
            'video_dibuat' => ['sometimes', 'integer', 'min:0'],
            'status_chat' => ['sometimes', 'integer', 'in:0,1'],
            'tanggal_dichat' => ['sometimes', 'nullable', 'date'],
        ]);
        if ($v->fails()) {
            return response()->json(['message' => 'Data tidak valid.', 'errors' => $v->errors()], 422);
        }

        $sendSample->update($v->validated());

        return response()->json(['id' => $sendSample->id, 'updated' => true]);
    }
}
