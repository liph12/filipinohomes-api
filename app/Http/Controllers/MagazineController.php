<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\Magazine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use App\Http\Resources\MagazineResourceCollection;
use App\Http\Resources\MagazineResource;
use App\Jobs\ReadMagazineText;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
class MagazineController extends Controller
{
    public function years()
    {
        $years = Magazine::query()
            ->whereNotNull('publish_year')
            ->distinct()
            ->orderByDesc('publish_year')
            ->pluck('publish_year')
            ->filter()
            ->values();

        return response()->json($years, 200);
    }

    /**
     * The cities that have at least one magazine, by name, for the public page's "Filter by city".
     * The same shape the city dropdown reads (GET /cities), with how many issues each has.
     */
    public function cities()
    {
        $counts = Magazine::query()
            ->whereNotNull('city_id')
            ->selectRaw('city_id, COUNT(*) as issues')
            ->groupBy('city_id')
            ->pluck('issues', 'city_id');

        $cities = City::query()
            ->with('province:id,name')
            ->whereIn('id', $counts->keys())
            ->get(['id', 'name', 'province_id'])
            ->map(fn (City $city) => $city->pickerRow() + ['issues' => (int) $counts[$city->id]])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json($cities, 200);
    }

    public function index(Request $request)
    {
        $query = Magazine::query()->with('city.province');

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            if ($term !== '') {
                $query->where(function ($q) use ($term) {
                    $q->where('title', 'like', "%{$term}%")
                      ->orWhere('description', 'like', "%{$term}%")
                      // The issue's city, by its name or its province's ("Davao", "del Sur").
                      ->orWhereHas('city', function ($city) use ($term) {
                          $city->where('name', 'like', "%{$term}%")
                              ->orWhereHas('province', fn ($province) => $province->where('name', 'like', "%{$term}%"));
                      });
                });
            }
        }

        // One city's issues (the public page's "Filter by city").
        if ($request->filled('city_id')) {
            $query->where('city_id', (int) $request->input('city_id'));
        }

        if ($request->filled('year')) {
            $year = (int) $request->input('year');
            if ($year > 0) {
                $query->where('publish_year', $year);
            }
            $items = $query->orderByDesc('publish_year')->orderByDesc('id')->get();
            return MagazineResource::collection($items);
        }

        $perPage = (int) $request->input('per_page', 10);
        if ($perPage < 1) { $perPage = 10; }

        return new MagazineResourceCollection(
            // Newest year first; within a year, the issue added last comes first.
            $query->orderByDesc('publish_year')->orderByDesc('id')->paginate($perPage)
        );
    }

    public function show($id)
    {
        return new MagazineResource($this->resolveMagazine($id));
    }

    /**
     * Look up a Magazine by numeric ID or by slug, memoized in the
     * Cache store for an hour. Invalidated automatically on save /
     * delete via Magazine model events (see Magazine::boot). Used by
     * both show() and streamPdf() so the DB roundtrip happens at
     * most once per magazine per hour regardless of which endpoint
     * is hit.
     */
    private function resolveMagazine($id): Magazine
    {
        $cacheKey = is_numeric($id)
            ? "magazine:by-id:{$id}"
            : "magazine:by-slug:{$id}";

        return Cache::remember($cacheKey, 3600, function () use ($id) {
            return is_numeric($id)
                ? Magazine::with('city.province')->findOrFail($id)
                : Magazine::with('city.province')->where('slug', $id)->firstOrFail();
        });
    }

    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'city_id' => 'nullable|integer|exists:cities,id',
            'slug' => 'nullable|string',
            'publish_year' => 'required|integer|min:1900|max:2100',
            'cover_photo.*' => 'nullable|string|url',
            'pdf_file.*' => 'nullable|string|url',
        ]);

        $magazine = Magazine::create([
            'title' => $request->title,
            'description' => $request->description,
            'city_id' => $request->city_id,
            'slug' => $request->slug ?? Str::slug($request->title),
            'publish_year' => $request->publish_year,
            'cover_photo' => $request->cover_photo,
            'pdf_file' => $request->pdf_file,
        ]);

        // Its words, for searching the magazines (MagazineText), once the dashboard has its answer.
        if (! empty($magazine->pdf_file)) {
            ReadMagazineText::dispatchAfterResponse($magazine->id);
        }

        return new MagazineResource($magazine);
    }

    public function update(Request $request, $id)
    {
        $magazine = Magazine::findOrFail($id);

        $request->validate([
            'title' => 'sometimes|string|max:255',
            'slug' => 'sometimes|nullable|string|unique:magazines,slug,' . $magazine->id,
            'description' => 'nullable|string',
            'city_id' => 'sometimes|nullable|integer|exists:cities,id',
            'publish_year' => 'sometimes|integer|min:1900|max:2100',
            'cover_photo.*' => 'nullable|string|url',
            'pdf_file.*' => 'nullable|string|url',
        ]);

        $magazine->update($request->only([
            'title',
            'slug',
            'description',
            'city_id',
            'publish_year',
            'cover_photo',
            'pdf_file',
        ]));

        // A new PDF: its words are read again.
        if ($magazine->wasChanged('pdf_file') && ! empty($magazine->pdf_file)) {
            ReadMagazineText::dispatchAfterResponse($magazine->id);
        }

        return new MagazineResource($magazine->load('city.province'));
    }

    public function streamPdf($id)
    {
        $magazine = $this->resolveMagazine($id);

        $pdfUrl = $magazine->pdf_file[0] ?? null;

        if (!$pdfUrl) {
            abort(404, 'No PDF available for this magazine.');
        }

        $disk = Storage::disk('local');
        $cachePath = "magazine-pdfs/{$magazine->id}.pdf";

        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline',
            'Access-Control-Allow-Origin' => '*',
            // Browser + intermediary CDN cache for a day. Subsequent
            // visits to the same magazine never re-enter PHP at all
            // once the CDN warms (configure a Cloudflare cache rule
            // for /api/magazines/*/pdf to actually realise this — the
            // header alone isn't enough, CF treats unknown
            // content-types as DYNAMIC by default).
            'Cache-Control' => 'public, max-age=86400',
        ];

        // ───────────────── Cache hit ─────────────────
        // Local disk cache is fresh when its mtime is >= the
        // magazine's updated_at. Any admin edit (new pdf_file URL,
        // title rename, etc.) bumps updated_at, automatically
        // invalidating the cached binary on the next request. Served
        // via Storage::response() which uses Symfony
        // BinaryFileResponse + sendfile when the SAPI supports it —
        // PHP never touches the file body.
        if ($disk->exists($cachePath)
            && $disk->lastModified($cachePath) >= $magazine->updated_at->timestamp
        ) {
            return $this->pdfFileResponse($disk->path($cachePath), $magazine, $headers);
        }

        // ──────────────── Cache miss ────────────────
        // Fetch from the upstream URL once and persist to local disk
        // before serving. Streamed in 8KB chunks so peak memory
        // stays in the kB range (see incident 2026-05-28,
        // "Allowed memory size of 134217728 bytes exhausted" — the
        // pre-stream implementation buffered the whole PDF body in
        // memory). Written to a temp path first and atomically
        // renamed into place so a failed mid-download never leaves a
        // truncated cache file behind.
        try {
            $upstream = Http::withOptions([
                'stream' => true,
                'connect_timeout' => 10,
                // No total-request cap — large PDFs take time to
                // transit from S3 and we don't want to artificially
                // abort partway through.
                'timeout' => 0,
            ])->get($pdfUrl);
        } catch (\Throwable $e) {
            report($e);
            abort(502, 'Failed to fetch PDF from storage.');
        }

        if (!$upstream->successful()) {
            abort(502, 'Failed to fetch PDF from storage.');
        }

        $body = $upstream->toPsrResponse()->getBody();

        $tempPath = $cachePath . '.tmp.' . bin2hex(random_bytes(4));
        $tempFullPath = $disk->path($tempPath);

        $tempDir = dirname($tempFullPath);
        if (!is_dir($tempDir) && !mkdir($tempDir, 0775, true) && !is_dir($tempDir)) {
            report(new \RuntimeException("Cannot create cache dir: {$tempDir}"));
            abort(500, 'Failed to cache PDF.');
        }

        $out = fopen($tempFullPath, 'wb');
        if ($out === false) {
            report(new \RuntimeException("Cannot open cache temp file: {$tempFullPath}"));
            abort(500, 'Failed to cache PDF.');
        }

        try {
            while (!$body->eof()) {
                $chunk = $body->read(8192);
                if ($chunk === '') {
                    break;
                }
                fwrite($out, $chunk);
            }
        } finally {
            fclose($out);
            $body->close();
        }

        $disk->move($tempPath, $cachePath);

        return $this->pdfFileResponse($disk->path($cachePath), $magazine, $headers);
    }

    /**
     * Serve the cached PDF with BYTE-RANGE support.
     *
     * Storage::response() is a StreamedResponse: it ignores a Range header and
     * always sends the whole file. pdf.js probes for `Accept-Ranges: bytes` and,
     * finding none, downloads the entire PDF before it can draw page one — for
     * a 98MB print-resolution issue that was 5–9 seconds of blank reader on a
     * fast connection and far longer on mobile data. Symfony's
     * BinaryFileResponse answers Range requests with 206 partial content
     * (prepare() does it), so the reader fetches the few MB page one needs and
     * streams the rest behind it. Both the site's MagazineViewer and the NATCON
     * reader read through this route.
     *
     * The three headers are exposed for CORS: the frontend is on another
     * origin, and pdf.js decides whether ranges are usable by READING them —
     * without Access-Control-Expose-Headers the browser hides them and pdf.js
     * silently falls back to the full download.
     */
    private function pdfFileResponse(string $path, Magazine $magazine, array $headers): BinaryFileResponse
    {
        $response = new BinaryFileResponse($path, 200, $headers, true);
        $response->setContentDisposition('inline', "{$magazine->slug}.pdf");
        $response->headers->set('Accept-Ranges', 'bytes');
        $response->headers->set('Access-Control-Expose-Headers', 'Accept-Ranges, Content-Length, Content-Range');

        return $response;
    }

    public function destroy($id)
    {
        $magazine = is_numeric($id)
            ? Magazine::find($id)
            : Magazine::where('slug', $id)->first();

        if (! $magazine) {
            return response()->json([
                'message' => 'Magazine not found',
                'id' => is_numeric($id) ? (int) $id : $id,
            ], 404);
        }

        $magazine->delete();

        return response()->json([
            'message' => 'Magazine deleted',
            'id' => $magazine->id,
        ], 200);
    }
}