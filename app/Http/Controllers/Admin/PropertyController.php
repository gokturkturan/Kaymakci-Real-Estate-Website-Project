<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\PropertyVideo;
use App\Support\PropertyTranslator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class PropertyController extends Controller
{
    public function index()
    {
        $properties = Property::with('images')->latest()->paginate(10);
        return view('admin.properties.index', compact('properties'));
    }

    public function create()
    {
        return view('admin.properties.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'price' => 'required|numeric|min:0',
            'location' => 'required|string|max:255',
            'bedrooms' => 'required|integer|min:0',
            'bathrooms' => 'required|integer|min:0',
            'area' => 'required|numeric|min:0',
            'king_size_bed_count' => 'required|integer|min:0',
            'single_bed_count' => 'required|integer|min:0',
            'images.*' => 'image|mimes:jpeg,png,jpg,webp|max:5120',
            'videos.*' => 'file|mimes:mp4,mov,webm|max:102400',
            'media_type_order' => 'nullable|array',
            'media_type_order.*' => 'in:image,video',
        ]);

        $validated['has_parking'] = $request->boolean('has_parking');
        $validated['description'] = $this->sanitizeDescription($validated['description']);

        $coordinates = $this->geocodeAddress($validated['location']);
        if ($coordinates) {
            $validated = array_merge($validated, $coordinates);
        }

        $property = Property::create($validated);

        PropertyTranslator::syncTranslations($property);

        $this->storeNewMedia($request, $property, 0);

        return redirect()->route('admin.properties.index')
            ->with('success', 'Immobilie wurde erfolgreich erstellt.');
    }

    public function edit(Property $property)
    {
        $property->load('images', 'videos');
        return view('admin.properties.edit', compact('property'));
    }

    public function update(Request $request, Property $property)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'price' => 'required|numeric|min:0',
            'location' => 'required|string|max:255',
            'bedrooms' => 'required|integer|min:0',
            'bathrooms' => 'required|integer|min:0',
            'area' => 'required|numeric|min:0',
            'king_size_bed_count' => 'required|integer|min:0',
            'single_bed_count' => 'required|integer|min:0',
            'media_order' => 'nullable|array',
            'media_order.*' => 'string',
            'images.*' => 'image|mimes:jpeg,png,jpg,webp|max:5120',
            'videos.*' => 'file|mimes:mp4,mov,webm|max:102400',
            'media_type_order' => 'nullable|array',
            'media_type_order.*' => 'in:image,video',
        ]);

        $validated['has_parking'] = $request->boolean('has_parking');
        $validated['description'] = $this->sanitizeDescription($validated['description']);

        if ($property->location !== $validated['location'] || $property->latitude === null || $property->longitude === null) {
            $coordinates = $this->geocodeAddress($validated['location']);
            $validated = array_merge($validated, $coordinates ?? ['latitude' => null, 'longitude' => null]);
        }

        $property->update($validated);

        PropertyTranslator::syncTranslations($property);

        $nextOrder = 0;

        if (!empty($validated['media_order'])) {
            $existingImages = $property->images()->get()->keyBy('id');
            $existingVideos = $property->videos()->get()->keyBy('id');

            foreach (collect($validated['media_order'])->unique() as $token) {
                [$type, $id] = array_pad(explode('-', $token, 2), 2, null);
                $id = (int) $id;

                if ($type === 'image' && $existingImages->has($id)) {
                    $existingImages[$id]->update(['order' => $nextOrder++]);
                    $existingImages->forget($id);
                } elseif ($type === 'video' && $existingVideos->has($id)) {
                    $existingVideos[$id]->update(['order' => $nextOrder++]);
                    $existingVideos->forget($id);
                }
            }

            foreach ($existingImages as $image) {
                $image->update(['order' => $nextOrder++]);
            }

            foreach ($existingVideos as $video) {
                $video->update(['order' => $nextOrder++]);
            }
        } else {
            $nextOrder = max($property->images()->max('order') ?? -1, $property->videos()->max('order') ?? -1) + 1;
        }

        $this->storeNewMedia($request, $property, $nextOrder);

        return redirect()->route('admin.properties.index')
            ->with('success', 'Immobilie wurde erfolgreich aktualisiert.');
    }

    private function storeNewMedia(Request $request, Property $property, int $order): void
    {
        $images = $request->file('images', []);
        $videos = $request->file('videos', []);
        $typeOrder = $request->input('media_type_order', []);

        if (empty($typeOrder)) {
            $typeOrder = array_merge(array_fill(0, count($images), 'image'), array_fill(0, count($videos), 'video'));
        }

        $imageIndex = 0;
        $videoIndex = 0;

        foreach ($typeOrder as $type) {
            if ($type === 'image' && isset($images[$imageIndex])) {
                $path = $images[$imageIndex]->store('properties', 'public');
                PropertyImage::create([
                    'property_id' => $property->id,
                    'url' => '/storage/' . $path,
                    'order' => $order++,
                ]);
                $imageIndex++;
            } elseif ($type === 'video' && isset($videos[$videoIndex])) {
                $path = $videos[$videoIndex]->store('property-videos', 'public');
                PropertyVideo::create([
                    'property_id' => $property->id,
                    'url' => '/storage/' . $path,
                    'order' => $order++,
                ]);
                $videoIndex++;
            }
        }
    }

    public function destroy(Property $property)
    {
        // Delete associated images from storage
        foreach ($property->images as $image) {
            $path = str_replace('/storage/', '', $image->url);
            Storage::disk('public')->delete($path);
        }

        // Delete associated videos from storage
        foreach ($property->videos as $video) {
            $path = str_replace('/storage/', '', $video->url);
            Storage::disk('public')->delete($path);
        }

        $property->delete();

        return redirect()->route('admin.properties.index')
            ->with('success', 'Immobilie wurde erfolgreich gelöscht.');
    }

    public function deleteImage(PropertyImage $image)
    {
        $path = str_replace('/storage/', '', $image->url);
        Storage::disk('public')->delete($path);
        $image->delete();

        if (request()->ajax() || request()->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Bild wurde erfolgreich gelöscht.');
    }

    public function deleteVideo(PropertyVideo $video)
    {
        $path = str_replace('/storage/', '', $video->url);
        Storage::disk('public')->delete($path);
        $video->delete();

        if (request()->ajax() || request()->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Video wurde erfolgreich gelöscht.');
    }

    /**
     * The description comes from a Quill rich-text editor. Strip anything
     * outside this formatting allowlist (e.g. <script>, event handler
     * attributes) before it's stored and fed to the translator.
     */
    private function sanitizeDescription(string $html): string
    {
        $allowedTags = '<p><br><strong><em><u><span><h1><h2><h3><ul><ol><li>';
        $clean = strip_tags($html, $allowedTags);

        // strip_tags() only removes disallowed tags, not attributes on the
        // ones we keep — drop every attribute except a <span> font-size
        // declaration (Quill's "size" format), so no onclick=/onerror=/
        // arbitrary CSS survives on an allowed tag.
        return preg_replace_callback(
            '/<(\w+)([^>]*)>/',
            function ($matches) {
                [, $tag, $attributes] = $matches;
                if (
                    strtolower($tag) === 'span'
                    && preg_match('/\sstyle\s*=\s*"([^"]*)"/i', $attributes, $style)
                    && preg_match('/^font-size:\s*\d+(\.\d+)?(px|em|rem|%);?$/i', trim($style[1]))
                ) {
                    return '<span style="' . trim($style[1]) . '">';
                }
                return "<{$tag}>";
            },
            $clean
        );
    }

    /**
     * Resolve an address to coordinates via Nominatim. Free-text search fails
     * when the address carries extra locality parts Nominatim doesn't know
     * (e.g. "63065 Offenbach am Main-Frankfurt-Ost"), so progressively
     * simpler variants are tried until one matches.
     */
    private function geocodeAddress(string $address): ?array
    {
        foreach ($this->geocodeQueries($address) as $index => $params) {
            if ($index > 0) {
                usleep(1100000); // Nominatim usage policy: max 1 request per second.
            }

            $coordinates = $this->queryNominatim($params);
            if ($coordinates) {
                return $coordinates;
            }
        }

        return null;
    }

    /**
     * Build the list of Nominatim queries to try, most specific first.
     */
    private function geocodeQueries(string $address): array
    {
        $address = trim(preg_replace('/\s+/u', ' ', $address));
        $parts = array_values(array_filter(array_map('trim', explode(',', $address)), 'strlen'));

        $queries = [['q' => $address]];
        $addQuery = function (array $params) use (&$queries) {
            if (!in_array($params, $queries, true)) {
                $queries[] = $params;
            }
        };

        $street = null;
        $postcode = null;
        $city = null;

        foreach ($parts as $part) {
            if (preg_match('/^(?:D-?\s*)?(\d{5})\s*(.*)$/u', $part, $match)) {
                $postcode = $match[1];
                $city = trim($match[2]) ?: null;
            } elseif ($street === null && preg_match('/\d/u', $part)) {
                $street = $part;
            }
        }

        if ($street === null && $parts) {
            $street = $parts[0];
        }

        if ($city !== null) {
            // "Offenbach am Main-Frankfurt-Ost" -> "Offenbach am Main",
            // "Frankfurt am Main (Sachsenhausen)" -> "Frankfurt am Main".
            $baseCity = trim(preg_replace('/\s*\(.*?\)\s*/u', ' ', $city));
            $baseCity = trim(preg_split('/\s*[-\/]\s*(?=\p{Lu})/u', $baseCity)[0] ?? $baseCity);

            if ($street !== null && $baseCity !== '' && $baseCity !== $city) {
                $addQuery(['q' => trim("{$street}, {$postcode} {$baseCity}")]);
            }
        }

        if ($street !== null && $postcode !== null) {
            $addQuery([
                'street' => $street,
                'postalcode' => $postcode,
                'countrycodes' => 'de',
            ]);
            $addQuery(['q' => "{$street}, {$postcode}"]);
        }

        return $queries;
    }

    private function queryNominatim(array $params): ?array
    {
        try {
            $response = Http::withoutVerifying()
                ->acceptJson()
                ->withUserAgent(config('app.name') . ' property geocoder')
                ->timeout(8)
                ->get('https://nominatim.openstreetmap.org/search', $params + [
                    'format' => 'jsonv2',
                    'limit' => 1,
                ]);

            $result = $response->json()[0] ?? null;
            if (!$response->successful() || !isset($result['lat'], $result['lon'])) {
                return null;
            }

            return [
                'latitude' => $result['lat'],
                'longitude' => $result['lon'],
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
