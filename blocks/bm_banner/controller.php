<?php

namespace Concrete\Package\BannerManagerKit\Block\BmBanner;

defined('C5_EXECUTE') or die('Access Denied.');

use Page;
use Permissions;
use Concrete\Core\Permission\Checker;
use Concrete\Core\Block\BlockController;
use BannerManagerKit\Entity\{Banner, SlidePosition};
use BannerManagerKit\Search\ItemList\Banners as BannerList;

class Controller extends BlockController
{
    protected $btTable = 'btBmBanner';
    protected $btDefaultSet = 'bm';
    protected $btInterfaceWidth = 800;
    protected $btInterfaceHeight = 600;
    protected $btCacheBlockOutput = true;
    protected $btCacheBlockOutputOnPost = false;
    protected $btCacheBlockOutputForRegisteredUsers = false;

    protected function getBanners(): array
    {
        $options = [
            '' => 'Choose a banner...',
        ];

        $bl = new BannerList();
        $banners = $bl->getResults();

        foreach ($banners as $banner) {
            $options[$banner->getID()] = $banner->getName();
        }

        return $options;
    }

    protected function getBanner(?string $bmBannersId = null): bool|Banner
    {
        if (is_null($bmBannersId) || $bmBannersId == '') {
            return false;
        }

        $banner = Banner::getByID((string) $bmBannersId);

        return $banner ?: false;
    }

    /**
     * Walk the banner's fallback chain to the first banner that is within its
     * schedule and has at least one slide within its own schedule.
     *
     * @return array{0: ?Banner, 1: array, 2: ?int} the banner (or null), its
     *                                              live slide entries, and the soonest future schedule boundary
     *                                              among the banners walked (for the output cache lifetime)
     */
    protected function resolveBanner(Banner $banner): array
    {
        $now = time();
        $next = null;

        foreach ($banner->getFallbackChain() as $candidate) {
            $entries = $this->getSlideEntries($candidate);

            $boundaries = [$candidate->getScheduleStart()?->getTimestamp(), $candidate->getScheduleEnd()?->getTimestamp()];
            foreach ($entries as $entry) {
                $boundaries[] = $entry['start'] ?? null;
                $boundaries[] = $entry['end'] ?? null;
            }
            foreach ($boundaries as $boundary) {
                if ($boundary !== null && $boundary > $now) {
                    $next = min($next ?? $boundary, $boundary);
                }
            }

            $live = $this->liveEntries($entries, $now);
            if ($live && $candidate->isCurrentlyActive()) {
                return [$candidate, $live, $next];
            }
        }

        return [null, [], $next];
    }

    /**
     * Entries whose slide is within its schedule at $now (boundaries inclusive,
     * as in Slide::isCurrentlyActive()). Done per request, after the cache.
     */
    protected function liveEntries(array $entries, int $now): array
    {
        return array_values(array_filter(
            $entries,
            fn($entry) => (($entry['start'] ?? null) === null || $entry['start'] <= $now)
                && (($entry['end'] ?? null) === null || $now <= $entry['end']),
        ));
    }

    protected function loadHelpers()
    {
        $this->set('banners', $this->getBanners());
    }

    /**
     * The permission-independent part of a banner's slide list: every position
     * ID, plus the pages its page-selector attributes point at. This is what
     * gets cached; the per-viewer read-permission filtering happens on every
     * request in getSlides() so one viewer's access never leaks to another.
     */
    protected function getSlideEntries(Banner $banner): array
    {
        $cache = $this->app->make(\Concrete\Core\Cache\Level\ExpensiveCache::class);
        $key = sprintf('bm_banner_slides_%s', $banner->getID());
        $c = Page::getCurrentPage();
        $fresh = $c && ($c->isEditMode() || (new Permissions($c))->canViewToolbar());

        $data = $cache->getItem($key);
        if (!$fresh && $cache->exists($key) && is_array($data->get())) {
            return $data->get();
        }

        $entries = [];
        $pageSelectorHandles = [];
        foreach ($this->positionQuery()->where('sp.banner = :banner')->setParameter('banner', $banner)->getQuery()->getResult() as $position) {
            $entry = $position->getSlide()->getExpressEntry();
            if (!$entry) {
                continue;
            }

            $typeId = $entry->getEntity()->getID();
            if (!isset($pageSelectorHandles[$typeId])) {
                $pageSelectorHandles[$typeId] = [];
                foreach ($entry->getEntity()->getAttributes() as $attr) {
                    if ($attr->getAttributeTypeHandle() === 'page_selector') {
                        $pageSelectorHandles[$typeId][] = $attr->getAttributeKeyHandle();
                    }
                }
            }

            $pages = [];
            foreach ($pageSelectorHandles[$typeId] as $handle) {
                $value = $entry->getAttribute($handle);
                $cID = $value instanceof Page ? $value->getCollectionID() : (int) $value;
                if ($cID > 0) {
                    $pages[] = $cID;
                }
            }

            $slide = $position->getSlide();
            $entries[] = [
                'id' => $position->getID(),
                'pages' => $pages,
                'start' => $slide->getScheduleStart()?->getTimestamp(),
                'end' => $slide->getScheduleEnd()?->getTimestamp(),
            ];
        }

        $data->set($entries)->expiresAfter(3600);
        $cache->save($data);

        return $entries;
    }

    /**
     * Slide position IDs the current viewer may see, or false when none.
     */
    protected function getSlides(array $entries)
    {
        $ids = [];
        foreach ($entries as $entry) {
            $allowed = true;
            foreach ($entry['pages'] as $cID) {
                $page = Page::getByID($cID);
                if ($page && !$page->isError() && !(new Checker($page))->canRead()) {
                    $allowed = false;
                    break;
                }
            }
            if ($allowed) {
                $ids[] = $entry['id'];
            }
        }

        return $ids ?: false;
    }

    /**
     * Positions with their slide, Express entry and attribute values fetched
     * in the same query, so reading a slide's attributes later costs no
     * further queries. Ordered by position.
     */
    protected function positionQuery()
    {
        return $this->app->make(\Doctrine\ORM\EntityManagerInterface::class)->createQueryBuilder()
            ->select('sp', 's', 'e', 'ev', 'gv')
            ->from(SlidePosition::class, 'sp')
            ->join('sp.slide', 's')
            ->leftJoin('s.expressEntry', 'e')
            ->leftJoin('e.attributes', 'ev')
            ->leftJoin('ev.generic_value', 'gv')
            ->orderBy('sp.position', 'ASC');
    }

    /**
     * Load the slides for the given position IDs in one query, in order.
     */
    protected function hydrateSlides(array $positionIds): array
    {
        $positions = $this->positionQuery()
            ->where('sp.id IN (:ids)')
            ->setParameter('ids', $positionIds)
            ->getQuery()
            ->getResult();

        $order = array_flip($positionIds);
        usort($positions, fn($a, $b) => $order[$a->getID()] <=> $order[$b->getID()]);

        return array_map(fn($position) => $position->getSlide(), $positions);
    }

    /**
     * Cache the rendered block (guests only - see $btCacheBlockOutputForRegisteredUsers)
     * until the next banner or slide schedule boundary, capped so edits show up promptly.
     */
    public function getBlockTypeCacheOutputLifetime()
    {
        $banner = $this->getBanner($this->bmBannersId);
        $next = $banner ? $this->resolveBanner($banner)[2] : null;

        return max(1, min(600, $next === null ? 600 : $next - time()));
    }

    public function validate($args)
    {
        $e = $this->app->make('error');
        if (empty($args['bmBannersId']) || !Banner::getByID((string) $args['bmBannersId'])) {
            $e->add(t('Please choose a banner.'));
        }

        return $e;
    }

    public function save($args)
    {
        $args['bmBannersId'] = (string) ($args['bmBannersId'] ?? '');
        parent::save($args);
    }

    public function getBlockTypeName()
    {
        return t('Banner');
    }

    public function getBlockTypeDescription()
    {
        return t('Add a Banner Manager Banner block.');
    }

    public function add()
    {
        $this->loadHelpers();
    }

    public function edit()
    {
        $this->loadHelpers();
    }

    public function view()
    {
        $banner = $this->getBanner($this->bmBannersId);
        [$banner, $entries] = $banner ? $this->resolveBanner($banner) : [null, []];
        $positions = $banner ? $this->getSlides($entries) : false;
        $this->set('banner', $banner ?? false);
        $this->set('positions', $positions);
        $this->set('slides', $positions === false ? false : $this->hydrateSlides($positions));
    }
}
