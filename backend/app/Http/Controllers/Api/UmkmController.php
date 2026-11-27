<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UmkmResource;
use App\Models\Submission;
use App\Models\Umkm;
use App\Models\UmkmItem;
use App\Support\MediaUrl;
use App\Support\UmkmCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UmkmController extends Controller
{
    /** Public list with ?category= &location= &q= &complete= filters. */
    public function index(Request $request)
    {
        $query = Umkm::query()->visible();

        if ($request->boolean('complete') || $request->query('complete') === '1') {
            $query->complete();
        }

        if (($cat = $request->query('category')) && $cat !== 'Semua') {
            $query->where('category', $cat);
        }

        if (($loc = $request->query('location')) && $loc !== 'Semua') {
            // "barat", "Kec. Balikpapan barat" and "Balikpapan Barat" are the
            // same kecamatan. The column is an enum of the canonical names
            // (every write path normalizes first), so one exact match is
            // enough; an unknown name matches nothing instead of erroring.
            $query->where('location', UmkmCatalog::normalizeLocation($loc) ?? $loc);
        }

        if (is_string($q = $request->query('q')) && ($q = trim($q)) !== '') {
            // Make "%" and "_" in a search literal. The escape character is
            // spelled out in the query because SQLite has no default one
            // (MySQL uses a backslash); "!" reads the same on both.
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_substr($q, 0, 100)).'%';
            $query->where(function ($sub) use ($like) {
                foreach (['name', 'tag', 'address'] as $column) {
                    $sub->orWhereRaw("{$column} like ? escape '!'", [$like]);
                }
            });
        }

        $umkms = $query->with(['items', 'photos'])->orderByDesc('rating')->orderBy('id')->get();

        return UmkmResource::collection($umkms);
    }

    /** Detail with menu items and reviews. */
    public function show(Request $request, Umkm $umkm)
    {
        // This route is public, so the `auth:sanctum` middleware never runs
        // and `$request->user()` would always be null. Resolving the guard
        // explicitly lets an owner preview their pending UMKM, an admin open
        // any UMKM, and a signed-in visitor get their favourite flag.
        $user = $request->user('sanctum');
        $isOwnerOrAdmin = $user && ($user->isAdmin() || $umkm->owner_id === $user->id);
        abort_unless($umkm->isVisible() || $isOwnerOrAdmin, 404);

        // Count real visits only: not the owner or an admin checking the page,
        // and one visit per visitor per UMKM per window - refreshing the page
        // (or hammering the endpoint) must not inflate the number. The counter
        // is only ever written here; no endpoint or import can set it.
        if (! $isOwnerOrAdmin && Cache::add($this->viewKey($request, $umkm, $user), true, now()->addHours(self::VIEW_WINDOW_HOURS))) {
            // Query-builder increment: a view is not an edit, so `updated_at` stays.
            DB::table('umkms')->where('id', $umkm->id)->increment('views');
            $umkm->views++;
        }

        $umkm->load(['items', 'photos', 'reviews' => fn ($q) => $q->latest()]);

        if ($user) {
            $umkm->is_favorite = $user->favorites()->where('umkm_id', $umkm->id)->exists();
        }

        return new UmkmResource($umkm);
    }

    /**
     * Create a UMKM.
     *
     * An owner's UMKM waits in the verification queue; one an admin adds is
     * published straight away (the admin *is* the verifier) and has no owner
     * account until one is linked.
     */
    public function store(Request $request)
    {
        $data = $this->validateData($request);
        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $this->assertItemImagesAllowed($data['items'] ?? [], $isAdmin, []);

        $umkm = DB::transaction(function () use ($data, $user, $isAdmin) {
            $umkm = Umkm::create([
                ...collect($data)->except('items')->all(),
                'owner_id' => $isAdmin ? null : $user->id,
                'verification' => $isAdmin ? 'disetujui' : 'menunggu',
                'status' => $data['status'] ?? 'aktif',
            ]);

            if (! empty($data['items'])) {
                $this->syncItems($umkm, $data['items']);
            }

            if (! $isAdmin) {
                Submission::openFor($umkm, $user);
            }

            return $umkm;
        });

        return (new UmkmResource($umkm->load(['items', 'photos'])))->response()->setStatusCode(201);
    }

    /** Owner edits their own UMKM. */
    public function update(Request $request, Umkm $umkm)
    {
        $this->authorizeOwner($request, $umkm);

        $data = $this->validateData($request, partial: true);

        if (array_key_exists('items', $data)) {
            $this->assertItemImagesAllowed(
                $data['items'],
                $request->user()->isAdmin(),
                $umkm->items()->whereNotNull('img')->pluck('img')->all(),
            );
        }

        DB::transaction(function () use ($umkm, $data, $request) {
            $umkm->update(collect($data)->except('items')->all());

            if (array_key_exists('items', $data)) {
                $this->syncItems($umkm, $data['items']);
            }
        });

        return new UmkmResource($umkm->load(['items', 'photos']));
    }

    /** Soft delete (moves to Trash). */
    public function destroy(Request $request, Umkm $umkm)
    {
        $this->authorizeOwner($request, $umkm);
        $umkm->delete();

        return response()->json(['message' => 'UMKM dipindahkan ke sampah.']);
    }

    /** Hours during which repeat visits by the same visitor count once. */
    private const VIEW_WINDOW_HOURS = 6;

    /** Signed-in visitors are keyed by account, guests by IP + browser. */
    private function viewKey(Request $request, Umkm $umkm, $user): string
    {
        $who = $user ? 'u'.$user->id : 'g'.sha1($request->ip().'|'.$request->userAgent());

        return "umkm-view:{$umkm->id}:{$who}";
    }

    private function authorizeOwner(Request $request, Umkm $umkm): void
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $umkm->owner_id === $user->id, 403, 'Bukan pemilik UMKM ini.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateData(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        // Accept any spelling of the kecamatan ("barat", "Kec. Balikpapan
        // Barat") and store the canonical one, so counts never split.
        if ($request->has('location') && ($location = UmkmCatalog::normalizeLocation($request->input('location')))) {
            $request->merge(['location' => $location]);
        }

        $bounds = UmkmCatalog::BOUNDS;

        $data = $request->validate([
            'name' => [$req, 'string', 'min:2', 'max:255'],
            'category' => [$req, Rule::in(UmkmCatalog::CATEGORIES)],
            'location' => [$req, Rule::in(UmkmCatalog::LOCATIONS)],
            'price_label' => ['nullable', 'string', 'max:255'],
            'tag' => ['nullable', 'string', 'max:2000'],
            'img_label' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'hours' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40', 'regex:/^[0-9+()\-\s.]{6,40}$/'],
            'ig' => ['nullable', 'string', 'max:255'],
            'list_label' => ['nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(UmkmCatalog::STATUSES)],
            // Map pin: both or neither, and inside Kota Balikpapan.
            'latitude' => ['nullable', 'numeric', 'required_with:longitude', "between:{$bounds['lat_min']},{$bounds['lat_max']}"],
            'longitude' => ['nullable', 'numeric', 'required_with:latitude', "between:{$bounds['lng_min']},{$bounds['lng_max']}"],
            'items' => ['sometimes', 'array', 'max:200'],
            'items.*.name' => ['required_with:items', 'string', 'max:255'],
            'items.*.price' => ['nullable', 'string', 'max:255'],
            'items.*.img' => ['nullable', 'string', 'max:255'],
            'items.*.available' => ['nullable', 'boolean'],
        ], [
            'name.required' => 'Nama usaha wajib diisi.',
            'name.min' => 'Nama usaha minimal 2 karakter.',
            'phone.regex' => 'Nomor telepon hanya boleh berisi angka, spasi, +, -, atau tanda kurung.',
            'status.in' => 'Status hanya boleh aktif, libur, atau tutup.',
            'category.required' => 'Kategori wajib dipilih.',
            'category.in' => 'Kategori tidak dikenali.',
            'location.required' => 'Wilayah wajib dipilih.',
            'location.in' => 'Wilayah tidak dikenali.',
            'items.*.name.required_with' => 'Setiap produk wajib punya nama.',
            'latitude.numeric' => 'Latitude harus berupa angka, misalnya -1.2654.',
            'longitude.numeric' => 'Longitude harus berupa angka, misalnya 116.8312.',
            'latitude.required_with' => 'Titik lokasi belum lengkap: latitude kosong.',
            'longitude.required_with' => 'Titik lokasi belum lengkap: longitude kosong.',
            'latitude.between' => 'Titik lokasi berada di luar Kota Balikpapan. Periksa lagi koordinatnya (latitude Balikpapan sekitar -1.0 sampai -1.4).',
            'longitude.between' => 'Titik lokasi berada di luar Kota Balikpapan. Periksa lagi koordinatnya (longitude Balikpapan sekitar 116.7 sampai 117.1).',
        ]);

        // Store a fixed precision (≈1 cm) so a pasted 15-digit value fits the column.
        foreach (['latitude', 'longitude'] as $axis) {
            if (isset($data[$axis])) {
                $data[$axis] = round((float) $data[$axis], 7);
            }
        }

        // The SPA echoes back the absolute photo links the API sent it; store
        // (and compare against) the relative form the database holds.
        if (isset($data['items'])) {
            $data['items'] = array_map(function (array $item) {
                if (isset($item['img'])) {
                    $item['img'] = MediaUrl::relative($item['img']);
                }

                return $item;
            }, $data['items']);
        }

        return $data;
    }

    /**
     * Owners may pick an `icon:*` key or keep a photo URL the UMKM already
     * has; new photos go through ProductPhotoController. This stops an owner
     * pointing an item at another UMKM's photo file (and later deleting it).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, string>  $existingImages
     */
    private function assertItemImagesAllowed(array $items, bool $isAdmin, array $existingImages): void
    {
        if ($isAdmin) {
            return;
        }

        foreach (array_values($items) as $i => $item) {
            $img = $item['img'] ?? null;
            if ($img === null || $img === '' || preg_match('/^icon:[a-z-]+$/', $img) || in_array($img, $existingImages, true)) {
                continue;
            }

            throw ValidationException::withMessages([
                "items.{$i}.img" => 'Foto produk harus diunggah lewat tombol Foto.',
            ]);
        }
    }

    /**
     * Replace the UMKM's products with the given list, in one bulk insert.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function syncItems(Umkm $umkm, array $items): void
    {
        $oldImages = $umkm->items()->whereNotNull('img')->pluck('img');
        $umkm->items()->delete();

        $now = now();
        $rows = array_map(function (array $item) use ($umkm, $now) {
            return [
                'umkm_id' => $umkm->id,
                'name' => $item['name'],
                'price' => $item['price'] ?? null,
                'img' => $item['img'] ?? null,
                'available' => (bool) ($item['available'] ?? true),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }, array_values($items));

        if ($rows) {
            $umkm->items()->insert($rows);
        }

        // Photos dropped by this edit ("Gunakan Ikon", removed rows) - only
        // once the new rows are committed, so a rollback never loses a file.
        DB::afterCommit(fn () => UmkmItem::deleteUnusedPhotos($oldImages));
    }
}
