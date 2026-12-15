<?php

namespace Concrete\Package\BannerManagerKit\Controller\SinglePage\Dashboard\BannerManager;

use Page;
use View;
use Concrete\Core\Express\Form\Renderer;
use Concrete\Core\Filesystem\ElementManager;
use Concrete\Core\Error\UserMessageException;
use Concrete\Core\Form\Context\ContextFactory;
use Concrete\Core\Http\ResponseFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Concrete\Core\Express\Form\Context\DashboardFormContext;
use Concrete\Core\Express\Form\Processor\ProcessorInterface;
use Concrete\Core\Page\Controller\DashboardSitePageController;
use Concrete\Core\Controller\Traits\DashboardExpressEntryDetailsTrait;
use Concrete\Package\BannerManagerKit\Controller\Search\Slides as SearchController;
use BannerManagerKit\Entity\{Banner, Slide as SlideEntity, SlidePosition, SlideType};
use BannerManagerKit\Search\ItemList\{Banners as BannerList, SlideTypes as SlideTypeList};

class Slides extends DashboardSitePageController
{
    use DashboardExpressEntryDetailsTrait;

    protected $helpers = [
        'form',
        'concrete/ui',
        'concrete/asset_library',
        'form/page_selector',
        'form/date_time',
    ];

    protected function getHeaderSearch()
    {
        if (!isset($this->headerSearch)) {
            $this->headerSearch = $this->app->make(ElementManager::class)->get('search/slides', [ 'headerSearchAction' => Page::getCurrentPage()->getCollectionLink() ], 'banner_manager_kit');
        }

        return $this->headerSearch;
    }

    protected function getBanners()
    {
        $bl = new BannerList();
        $banners = $bl->getResults();
        return $banners;
    }

    protected function getSlideTypes()
    {
        $types = [
            '' => 'Choose type...',
        ];
        $stl = new SlideTypeList();
        $sts = $stl->getResults();

        foreach ($sts as $st) {
            $types[$st->getID()] = $st->getName();
        }

        return $types;
    }

    protected function validate($args)
    {
        $vstrings = $this->app->make('helper/validation/strings');


        if (!$vstrings->notempty($args['name'])) {
            $this->error->add(t('Please enter a name'));
        }

        if ($vstrings->notempty($args['name']) && !$vstrings->notempty($args['handle'])) {
            $this->error->add(t('Please enter a handle'));
        }

        if (!$vstrings->notempty($args['slideType'])) {
            $this->error->add(t('Please choose a slide type'));
        }

        if (is_array($args['banners']) && count($args['banners']) < 1) {
            $this->error->add(t('Please choose a banner'));
        }

        $formDateTime = $this->app->make('helper/form/date_time');
        $scheduleStart = $formDateTime->translate('scheduleStart', $args, true);
        $scheduleEnd = $formDateTime->translate('scheduleEnd', $args, true);

        if ($scheduleStart && $scheduleEnd && $scheduleEnd <= $scheduleStart) {
            $this->error->add(t('The schedule end date must be after the start date.'));
        }
    }

    /**
     * The Express form / entry IDs arrive in the request, so make sure they
     * belong to the slide type's own entity before touching them.
     */
    protected function assertExpressOwnership($express, $form, $expressEntry): void
    {
        if ($form !== null && $form->getEntity()->getID() !== $express->getID()) {
            throw new UserMessageException(t('Invalid Express Form.'));
        }

        if ($expressEntry !== null && $expressEntry->getEntity()->getID() !== $express->getID()) {
            throw new UserMessageException(t('Invalid Express Entry.'));
        }
    }

    protected function saveExpressDetails()
    {
        $slideType = SlideType::getByID((string) $this->request->request->get('slideType'));
        $express = $slideType->getExpressObject();

        $r = $this->entityManager->getRepository('\Concrete\Core\Entity\Express\Form');
        $form = $r->findOneById($this->request->request->get('express_form_id'));

        $expressEntry = null;
        if ($this->request->request->has('entry_id')) {
            $expressEntry = $this->entityManager->getRepository('Concrete\Core\Entity\Express\Entry')
                ->findOneById($this->request->request->get('entry_id'));
        }

        $this->assertExpressOwnership($express, $form, $expressEntry);

        if ($form !== null) {
            $eh = $this->app->make('express');
            $controller = $eh->getEntityController($express);

            $notifier = $controller->getNotifier();
            $notifications = $notifier->getNotificationList();

            $manager = $controller->getEntryManager($this->request);

            if ($expressEntry === null) {
                // create
                $expressEntry = $manager->addEntry($express, $this->getSite());
                $expressEntry = $manager->saveEntryAttributesForm($form, $expressEntry);
                $notifier->sendNotifications($notifications, $expressEntry, ProcessorInterface::REQUEST_TYPE_ADD);

                return $expressEntry;
            }
            // update
            $manager->saveEntryAttributesForm($form, $expressEntry);
            $notifier->sendNotifications($notifications, $expressEntry, ProcessorInterface::REQUEST_TYPE_UPDATE);

            return $expressEntry;

        }
        throw new UserMessageException(t('Invalid Express Form.'));

    }

    /**
     * Everything only the add/edit form needs - kept out of on_start() so the
     * list view and the ajax/delete actions don't pay for it.
     */
    protected function prepareForm()
    {
        $this->requireAsset('banner_manager_kit/slides');

        $this->set('banners', $this->getBanners());
        $this->set('types', $this->getSlideTypes());
    }

    protected function validateExpress()
    {
        $slideType = SlideType::getByID((string) $this->request->request->get('slideType'));
        $express = $slideType->getExpressObject();

        $r = $this->entityManager->getRepository('\Concrete\Core\Entity\Express\Form');
        $form = $r->findOneById($this->request->request->get('express_form_id'));

        $expressEntry = null;
        if ($this->request->request->has('entry_id')) {
            $expressEntry = $this->entityManager->getRepository('Concrete\Core\Entity\Express\Entry')
                ->findOneById($this->request->request->get('entry_id'));
        }

        $this->assertExpressOwnership($express, $form, $expressEntry);

        if ($form !== null) {
            $eh = $this->app->make('express');
            $controller = $eh->getEntityController($express);
            $processor = $controller->getFormProcessor();
            $validator = $processor->getValidator($this->request);

            if ($expressEntry === null) {
                $validator->validate($form);
            } else {
                $validator->validate($form, $expressEntry);
            }

            foreach ($validator->getErrorList()->getList() as $error) {
                $this->error->addError($error);
            }
        } else {
            throw new UserMessageException(t('Invalid Express Form.'));
        }
    }

    protected function getSlide($id = false)
    {
        return SlideEntity::getByID($id);
    }

    public function view()
    {
        $reset = false;

        if ($this->request->isPost()) {
            if (!$this->token->validate('slide-search')) {
                $this->error->add($this->token->getErrorMessage());
            } else {
                $reset = true;
            }
        }

        $search = $this->app->make(SearchController::class);
        $search->search($reset);

        $result = $search->getSearchResultObject();

        $this->set('result', $result);
        $this->set('items', $result->getItems());
        $this->set('pagination', $result->getPaginationHTML());

        $allowed_num_results = array_combine(
            $search->getAllowedPaginationSizes(),
            $search->getAllowedPaginationSizes(),
        );

        $params = $search->getStickyRequest()->getSearchRequest();
        $this->set('name', isset($params['name']) ? $params['name'] : '');

        if (isset($params['num_results']) && isset($allowed_num_results[$params['num_results']])) {
            $num_results = (int) $params['num_results'];
        } else {
            $num_results = $search->getDefaultPaginationSize();
        }

        $this->set('num_results', $num_results);
        $this->set('params', $params);
        $this->set('allowed_num_results', $allowed_num_results);

        $headerSearch = $this->getHeaderSearch();
        $this->set('headerSearch', $headerSearch);
    }

    public function add()
    {
        $this->requireAsset('core/sitemap');
        $this->prepareForm();
    }

    public function addSlideModal()
    {
        $this->requireAsset('core/sitemap');
        $this->prepareForm();
    }

    public function details($id = false)
    {
        if (!$id) {
            $this->buildRedirect('/dashboard/banner_manager/slides/')->send();
        }

        $entity = SlideEntity::getByID($id);

        if (!$entity) {
            $this->buildRedirect('/dashboard/banner_manager/slides/')->send();
        }

        $this->set('entity', $entity);
        $this->prepareForm();
    }

    public function save()
    {
        if ($this->post()) {
            $post = $this->post();

            if (!$this->token->validate('submit', $this->request->request->get('submit_token'))) {
                $this->error->add($this->token->getErrorMessage());
            }

            $th = $this->app->make('helper/text');
            // The handle is only ever derived server-side; a posted value is ignored.
            if (empty($post['id'])) {
                $post['handle'] = $th->urlify((string) ($post['name'] ?? ''));

                if (SlideEntity::getByHandle($post['handle'])) {
                    $this->error->add(t('Handle already in use.'));
                }
            } else {
                $existing = SlideEntity::getByID((string) $post['id']);
                $post['handle'] = $existing ? $existing->getHandle() : '';
            }

            $returnBannerId = (string) $this->request->query->get('bannerId');
            if ($returnBannerId !== '') {
                $post['banners'][] = $returnBannerId;
            }
            // The returning banner's checkbox is usually ticked already; without this a new slide gets one position per entry.
            if (isset($post['banners']) && is_array($post['banners'])) {
                $post['banners'] = array_values(array_unique(array_map('strval', $post['banners'])));
            }

            if ((string) ($post['slideType'] ?? '') !== '') {
                $type = SlideType::getByID((string) $post['slideType']);
            } else {
                throw new UserMessageException(t('Slide Type (ID: %s) not found', (string) ($post['slideType'] ?? '')), 404);
            }

            $this->validate($post);
            $this->validateExpress();

            if (!$this->error->has()) {
                $newSlide = false;

                if (isset($post['id'])) {
                    $entity = SlideEntity::getByID((string) $post['id']);
                    if (!$entity) {
                        throw new UserMessageException(t('Unable to find the specified Slide.'), 404);
                    }
                    $bannerIds = $entity->getBannerIds();
                }

                if (!isset($entity)) {
                    $newSlide = true;
                    $entity = new SlideEntity();
                }

                $entity->setHandle($post['handle']);
                $entity->setName($post['name']);
                $entity->setSlideType($type);

                $formDateTime = $this->app->make('helper/form/date_time');
                $entity->setScheduleStart($formDateTime->translate('scheduleStart', $post, true));
                $entity->setScheduleEnd($formDateTime->translate('scheduleEnd', $post, true));

                $expressEntry = $this->saveExpressDetails($this->request);
                $entity->setExpressEntry($expressEntry);

                $this->entityManager->persist($entity);

                if (isset($bannerIds) && is_array($bannerIds)) {
                    $diff = array_diff($bannerIds, $post['banners']);
                }

                if (isset($post['banners'])) {
                    foreach ($post['banners'] as $bannerId) {
                        if ((isset($bannerIds) && is_array($bannerIds)) && in_array($bannerId, $bannerIds)) {
                            continue;
                        }

                        $banner = Banner::getByID($bannerId);
                        if ($banner) {
                            $slidePosition = SlidePosition::getBySlideAndBanner($entity->getID(), $bannerId);

                            if (!$slidePosition) {
                                $slidePosition = new SlidePosition();
                            }

                            // IDs are GUIDs, so a new slide goes to the end of the banner by count.
                            $position = $newSlide ? $banner->getSlidePositionsCount() : $slidePosition->getPosition();

                            $slidePosition->setBanner($banner);
                            $slidePosition->setSlide($entity);
                            $slidePosition->setPosition((int) $position);
                            $this->entityManager->persist($slidePosition);
                            $banner->clearCache();
                        }
                    }
                }

                if (isset($diff) && is_array($diff) && $diff) {
                    foreach ($entity->getSlidePositions() as $position) {
                        if (in_array($position->getBanner()->getID(), $diff)) {
                            $this->entityManager->remove($position);
                            $position->getBanner()->clearCache();
                        }
                    }
                }

                $this->entityManager->flush();

                // The slide's own content may have changed, not just its placement.
                foreach ($entity->getBannerIds() as $bannerId) {
                    $banner = Banner::getByID($bannerId);
                    if ($banner) {
                        $banner->clearCache();
                    }
                }

                $this->flash('success', t('Slide Saved.'));

                if ($returnBannerId !== '') {
                    return $this->buildRedirect('/dashboard/banner_manager/banners/details/' . $returnBannerId)->send();
                }
                return $this->buildRedirect('/dashboard/banner_manager/slides/')->send();

            }
            $this->set('formContent', $post);
            $this->prepareForm();

        }
    }

    public function delete($id = false)
    {
        $rf = $this->app->make(ResponseFactoryInterface::class);

        if (!$this->token->validate('delete-slide-id-' . $id)) {
            $this->error->add($this->token->getErrorMessage());
        } else {
            $entity = SlideEntity::getByID($id);

            if ($entity) {
                $expressEntry = $entity->getExpressEntry();
                // Set deleted message
                $this->flash('success', t('Slide Deleted.'));

                // Banner caches must be dropped before the positions go away.
                foreach ($entity->getBannerIds() as $bannerId) {
                    $banner = Banner::getByID($bannerId);
                    if ($banner) {
                        $banner->clearCache();
                    }
                }

                // run the delete.
                if ($expressEntry) {
                    $this->entityManager->remove($expressEntry);
                }
                $this->entityManager->remove($entity);
                $this->entityManager->flush();

                return $rf->json(true);
            }
            $this->error->add(t('Unable to find the specified Slide Details.'));

        }

        return $rf->json($this->error->jsonSerialize());
    }

    /**
     * Copies a slide and its Express entry. The copy isn't placed on any
     * banner - the editor chooses that on the copy's own page.
     */
    public function duplicate($id = false)
    {
        $id = (string) $id;

        if ($id === '' || !$this->request->isPost() || !$this->token->validate('duplicate-slide-id-' . $id)) {
            $this->flash('error', $this->token->getErrorMessage());

            return $this->buildRedirect('/dashboard/banner_manager/slides/')->send();
        }

        $source = SlideEntity::getByID($id);
        $slideType = $source ? $source->getSlideType() : null;
        if (!$source || !$slideType) {
            $this->flash('error', t('Unable to find the specified Slide Details.'));

            return $this->buildRedirect('/dashboard/banner_manager/slides/')->send();
        }

        $th = $this->app->make('helper/text');
        $name = t('Copy of %s', $source->getName());
        $baseHandle = $th->urlify($name);
        $handle = $baseHandle;
        for ($i = 2; SlideEntity::getByHandle($handle); ++$i) {
            $handle = $baseHandle . '-' . $i;
        }

        $copy = new SlideEntity();
        $copy->setName($name)->setHandle($handle)->setSlideType($slideType);
        $copy->setScheduleStart($source->getScheduleStart() ? clone $source->getScheduleStart() : null);
        $copy->setScheduleEnd($source->getScheduleEnd() ? clone $source->getScheduleEnd() : null);

        $sourceEntry = $source->getExpressEntry();
        if ($sourceEntry) {
            $express = $slideType->getExpressObject();
            $manager = $this->app->make('express')->getEntityController($express)->getEntryManager($this->request);
            $copyEntry = $manager->addEntry($express, $this->getSite());

            // Cloning resets the value's id, so each entry owns its own values.
            foreach ($sourceEntry->getAttributes() as $value) {
                $valueObject = $value->getValueObject();
                if ($valueObject) {
                    $copyEntry->setAttribute($value->getAttributeKey(), clone $valueObject);
                }
            }
            $copy->setExpressEntry($copyEntry);
        }

        $this->entityManager->persist($copy);
        $this->entityManager->flush();

        $this->flash('success', t('Slide Duplicated.'));

        return $this->buildRedirect('/dashboard/banner_manager/slides/details/' . $copy->getID())->send();
    }

    public function get_type_controls()
    {
        $slideTypeId = (string) $this->request->query->get('slideTypeId');
        $expressEntryId = (int) $this->request->query->get('expressEntry') ?: false;

        $slideType = SlideType::getByID($slideTypeId);
        if (!is_object($slideType)) {
            throw new UserMessageException(t('Slide type not found'), 404);
        }

        $express = $slideType->getExpressObject();
        if (!is_object($express)) {
            throw new UserMessageException(t('Express Object not found'), 404);
        }

        $form = $express->getDefaultEditForm();
        if (!is_object($form)) {
            throw new UserMessageException(t('Express Form not found'), 404);
        }

        if ($expressEntryId) {
            $expressEntry = $this->entityManager->getRepository('Concrete\Core\Entity\Express\Entry')
                ->findOneById($expressEntryId);

            if (!is_object($expressEntry)) {
                throw new UserMessageException(t('Express Entry not found'), 404);
            }

            // Only entries of this slide type's own entity may be rendered; after a type change show a blank form (save creates a new entry).
            if ($expressEntry->getEntity()->getID() !== $express->getID()) {
                unset($expressEntry);
            }
        }

        $eh = \Core::make('express');
        $controller = $eh->getEntityController($express);
        $factory = new ContextFactory($controller);
        $context = $factory->getContext(new DashboardFormContext());

        $renderer = new Renderer($context, $form);
        if (!is_object($renderer)) {
            throw new UserMessageException(t('Form Renderer Error'), 400);
        }

        ob_start();
        $view = new View();
        if (isset($expressEntry)) {
            echo '<input type="hidden" name="entry_id" value="' . $expressEntry->getID() . '">';
            echo $renderer->render($expressEntry);
        } else {
            echo $renderer->render();
        }
        $html = ob_get_contents();
        ob_end_clean();

        return new JsonResponse([ 'html' => $html ]);
    }
}
