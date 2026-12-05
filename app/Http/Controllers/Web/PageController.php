<?php

namespace App\Http\Controllers\Web;

use App\Enums\ModerationStatus;
use App\Enums\PlaceEventKind;
use App\Enums\PlaceStatus;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Category;
use App\Models\Governorate;
use App\Models\Photo;
use App\Models\Place;
use App\Models\PlaceEvent;
use App\Models\PlaceMenuItem;
use App\Models\PlaceOffer;
use App\Models\Review;
use App\Services\FeaturedService;
use App\Services\GoldFeatures;
use App\Services\OpeningHours;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

class PageController extends Controller
{
    private function active()
    {
        return Governorate::where('is_active', true)->with(['areas' => fn ($q) => $q->orderBy('name_ar')])->orderBy('name_ar')->get();
    }

    /** Public listings: published places in active governorates only. */
    private function places()
    {
        return Place::with(['category', 'area'])->where('status', PlaceStatus::Published)
            ->whereIn('governorate_id', Governorate::where('is_active', true)->select('id'));
    }

    public function home()
    {
        return view('pages.home', ['categories' => Category::orderBy('sort_order')->get(), 'governorates' => $this->active()]);
    }

    public function nearby()
    {
        return view('pages.nearby', ['categories' => Category::orderBy('sort_order')->get(), 'governorates' => $this->active()]);
    }

    public function category(Category $category, FeaturedService $featured)
    {
        $places = $this->places()->where('category_id', $category->id)->orderBy('name')->limit(100)->get();

        return view('pages.list', ['title' => $category->name_ar, 'crumb' => $category->name_ar, 'places' => $places,
            'featured' => $featured->forListing($category->id, null, null, $featured->maxForCategory()),
            'description' => "{$category->name_ar}: أماكن منشورة في دليل الأماكن مع العنوان ورقم الهاتف."]);
    }

    public function governorate(Governorate $governorate)
    {
        abort_unless($governorate->is_active, 404);

        return $this->listing($governorate, null, request('category'));
    }

    public function area(Governorate $governorate, string $area)
    {
        abort_unless($governorate->is_active, 404);
        $areaModel = Area::where('governorate_id', $governorate->id)->where('slug', $area)->firstOrFail();

        return $this->listing($governorate, $areaModel, request('category'));
    }

    private function listing(Governorate $g, ?Area $area, ?string $categorySlug)
    {
        $cat = $categorySlug ? Category::where('slug', $categorySlug)->first() : null;
        $q = $this->places()->where('governorate_id', $g->id);
        $base = $area ? "/g/{$g->slug}/{$area->slug}" : "/g/{$g->slug}";
        if ($area) {
            $q->where('area_id', $area->id);
        }
        if ($cat) {
            $q->where('category_id', $cat->id);
        }
        $title = ($cat ? $cat->name_ar.' في ' : 'أماكن في ').($area ? $area->name_ar.'، ' : '').$g->name_ar;
        $filters = [['label' => 'الكل', 'url' => $base, 'on' => ! $cat]];
        foreach (Category::orderBy('sort_order')->get() as $c) {
            $filters[] = ['label' => $c->name_ar, 'url' => $base.'?category='.$c->slug, 'on' => $cat?->id === $c->id];
        }

        $featured = app(FeaturedService::class);

        return view('pages.list', ['title' => $title, 'crumb' => $title, 'places' => $q->orderBy('name')->limit(100)->get(), 'filters' => $filters,
            'featured' => $featured->forListing($cat?->id, $g->id, $area?->id, $featured->maxForCategory()),
            'description' => "{$title}: قائمة أماكن مع العنوان ورقم الهاتف."]);
    }

    public function place(Request $request, Place $place)
    {
        abort_unless($place->status === PlaceStatus::Published && $place->governorate->is_active, 404);
        $place->load(['category', 'area', 'governorate']);
        PlaceEvent::record($place, PlaceEventKind::View, (string) $request->ip());

        $hours = app(OpeningHours::class);
        $reviews = Review::with('user')->where('place_id', $place->id)->where('status', ModerationStatus::Published)->latest()->limit(50)->get();

        return view('pages.place', ['featured' => app(FeaturedService::class)->isFeatured($place), 'place' => $place, 'pinned' => $place->location_status->value === 'pinned' && $place->latitude !== null,
            'reviews' => $reviews, 'ratingAvg' => $reviews->count() ? round($reviews->avg('rating'), 1) : null, 'ratingCount' => $reviews->count(),
            // Gold feature "review_priority": the owner's reply is labelled official while the place is gold.
            'officialReply' => app(GoldFeatures::class)->placeHas($place, 'review_priority'),
            'photos' => Photo::where('place_id', $place->id)->where('status', ModerationStatus::Published)->latest()->limit(20)->get(),
            'menu' => app(GoldFeatures::class)->placeHas($place, 'menu') ? PlaceMenuItem::where('place_id', $place->id)->where('is_available', true)->orderBy('sort')->orderBy('id')->get() : collect(),
            'offers' => app(GoldFeatures::class)->placeHas($place, 'offers') ? PlaceOffer::currentFor($place->id)->get() : collect(),
            // Gold feature "branches": the other published places of the same account, linked as a branch group.
            'branches' => $place->claimed_business_account_id && app(GoldFeatures::class)->placeHas($place, 'branches')
                ? Place::with(['area', 'governorate'])->where('claimed_business_account_id', $place->claimed_business_account_id)->where('status', PlaceStatus::Published)->whereKeyNot($place->id)->orderBy('name')->limit(20)->get()
                : collect(),
            'hours' => $hours->describe($place->id), 'openStatus' => $hours->status($place->id)]);
    }

    public function sitemap(): Response
    {
        // The id query is the slow part at 12k places; ten minutes of staleness is fine for a sitemap.
        $xml = Cache::remember('sitemap.xml.'.md5(url('/')), 600, fn () => $this->buildSitemap());

        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }

    private function buildSitemap(): string
    {
        $urls = ['/', '/nearby'];
        foreach (Category::all() as $c) {
            $urls[] = "/c/{$c->slug}";
        }
        foreach ($this->active() as $g) {
            $urls[] = "/g/{$g->slug}";
            foreach ($g->areas as $a) {
                $urls[] = "/g/{$g->slug}/{$a->slug}";
            }
        }
        // url() per entry is expensive at this size: build the prefix once and concatenate.
        $base = rtrim(url('/'), '/');
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($urls as $u) {
            $xml .= '<url><loc>'.e($u === '/' ? url('/') : $base.$u).'</loc></url>';
        }

        // One query for the ids, no models: the sitemap only needs the id. Chunking cost a
        // round trip per 1000 places and gave nothing back at this table size.
        $ids = Place::query()->where('status', PlaceStatus::Published)
            ->whereIn('governorate_id', Governorate::where('is_active', true)->select('id'))
            ->orderBy('id')->pluck('id');
        $places = '';
        foreach ($ids as $id) {
            // ids are integers from the database, so they need no escaping.
            $places .= '<url><loc>'.$base.'/places/'.(int) $id.'</loc></url>';
        }
        $xml .= $places;

        return $xml.'</urlset>';
    }

    public function robots(): Response
    {
        return response("User-agent: *\nDisallow:\nSitemap: ".url('/sitemap.xml')."\n", 200, ['Content-Type' => 'text/plain']);
    }

    public function offline()
    {
        return view('pages.offline');
    }
}
