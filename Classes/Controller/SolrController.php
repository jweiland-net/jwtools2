<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/jwtools2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Jwtools2\Controller;

use ApacheSolrForTypo3\Solr\Domain\Site\Site;
use ApacheSolrForTypo3\Solr\IndexQueue\Indexer;
use ApacheSolrForTypo3\Solr\IndexQueue\Item;
use ApacheSolrForTypo3\Solr\IndexQueue\Queue;
use ApacheSolrForTypo3\Solr\System\Configuration\TypoScriptConfiguration;
use JWeiland\Jwtools2\Backend\SolrDocHeader;
use JWeiland\Jwtools2\Service\SolrService;
use JWeiland\Jwtools2\Traits\InjectPageRendererTrait;
use JWeiland\Jwtools2\Traits\InjectRegistryTrait;
use JWeiland\Jwtools2\Traits\InjectSchedulerRepositoryTrait;
use JWeiland\Jwtools2\Traits\InjectSolrRepositoryTrait;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Annotation as Extbase;
use TYPO3Fluid\Fluid\View\TemplateAwareViewInterface;

class SolrController extends AbstractController
{
    use InjectSolrRepositoryTrait;
    use InjectSchedulerRepositoryTrait;
    use InjectRegistryTrait;
    use InjectPageRendererTrait;

    public function __construct(
        ModuleTemplateFactory $moduleTemplateFactory,
        private readonly ConnectionPool $connectionPool,
    ) {
        parent::__construct($moduleTemplateFactory);
    }

    public function initializeView($view): void
    {
        if ($view instanceof TemplateAwareViewInterface) {
            $this->pageRenderer->loadJavaScriptModule('@jweiland/jwtools2/solr-backend-module.js');
            $this->renderDocHeader();
            $this->checkSchedulerTaskConfig();
        }
    }

    /**
     * Never bookmark data modifying actions. Point to their form/view instead.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function getShortcutActionMapping(): array
    {
        return [
            'indexOneRecord' => 'showIndexQueue',
            'clearIndex' => 'showClearIndexForm',
        ];
    }

    /**
     * The clear index form renders its own validation errors next to the
     * affected step. Suppress the generic Extbase error message there.
     */
    #[\Override]
    protected function getErrorFlashMessage(): bool|string
    {
        if ($this->actionMethodName === 'clearIndexAction') {
            return false;
        }

        return parent::getErrorFlashMessage();
    }

    public function listAction(): ResponseInterface
    {
        $sites = $this->sortSitesByRootPageUid($this->solrRepository->findAllAvailableSites());
        $this->pageRenderer->addInlineLanguageLabelFile(
            'EXT:jwtools2/Resources/Private/Language/locallang.xlf',
            'mod.solr.js.',
        );

        $this->moduleTemplate->assign('sites', $sites);
        $this->moduleTemplate->assign('configurationNamesOfAllSites', $this->getEnabledConfigurationNamesOfSites($sites));
        $this->moduleTemplate->assign('currentRootPageUid', $this->registry->get('jwtools2-solr', 'rootPageId', 0));

        return $this->moduleTemplate->renderResponse('Solr/List');
    }

    /**
     * Union of the enabled index queue configuration names of all given sites
     * in order of their first occurrence.
     *
     * @param Site[] $sites
     * @return string[]
     */
    private function getEnabledConfigurationNamesOfSites(array $sites): array
    {
        $configurationNames = [];
        foreach ($sites as $site) {
            $configurationNames = array_merge(
                $configurationNames,
                $site->getSolrConfiguration()->getEnabledIndexQueueConfigurationNames(),
            );
        }

        return array_values(array_unique($configurationNames));
    }

    /**
     * Sort sites by root page UID for display purposes only.
     * Do not move this into SolrRepository::findAllAvailableSites(),
     * as NextRunViewHelper relies on the original order of that method.
     *
     * @param Site[] $sites
     * @return Site[]
     */
    private function sortSitesByRootPageUid(array $sites): array
    {
        uasort(
            $sites,
            static fn(Site $site, Site $otherSite): int => $site->getRootPageId() <=> $otherSite->getRootPageId(),
        );

        return $sites;
    }

    public function showAction(int $rootPageUid): ResponseInterface
    {
        $site = $this->solrRepository->findByRootPage($rootPageUid);
        $this->moduleTemplate->assign('site', $site);
        $this->moduleTemplate->assign('memoryPeakUsage', $this->registry->get('jwtools2-solr', 'memoryPeakUsage', 0));

        return $this->moduleTemplate->renderResponse('Solr/Show');
    }

    public function showIndexQueueAction(int $rootPageUid, string $configurationName): ResponseInterface
    {
        $site = $this->solrRepository->findByRootPage($rootPageUid);
        if ($site instanceof Site) {
            $solrConfiguration = $site->getSolrConfiguration()->getIndexQueueConfigurationByName($configurationName);
            $this->moduleTemplate->assign('site', $site);
            $this->moduleTemplate->assign('solrConfiguration', $solrConfiguration);
            $this->moduleTemplate->assign('configurationName', $configurationName);
        }

        return $this->moduleTemplate->renderResponse('Solr/ShowIndexQueue');
    }

    public function indexOneRecordAction(
        int $rootPageUid,
        string $configurationName,
        ?int $recordUid,
        int $languageUid = 0,
    ): ResponseInterface {
        if ($recordUid === null) {
            $this->addFlashMessage(
                'Please enter a record UID before submitting the form',
                'Record UID empty',
                ContextualFeedbackSeverity::ERROR,
            );
        } else {
            $site = $this->solrRepository->findByRootPage($rootPageUid);
            if ($site instanceof Site) {
                $item = $this->getIndexQueueItem($rootPageUid, $configurationName, $recordUid);
                if ($item instanceof Item) {
                    if ($this->indexItem($item, $site->getSolrConfiguration())) {
                        $this->addFlashMessage(
                            'Solr Index Queue Item was successfully indexed to Solr Server',
                            'Item Indexed',
                        );
                    } else {
                        $this->addFlashMessage(
                            'Indexing Solr Queue Item object failed. Please check logs. Record UID: ' . $recordUid,
                            'Indexing Failed',
                            ContextualFeedbackSeverity::ERROR,
                        );
                    }
                } else {
                    $this->addFlashMessage(
                        'Solr Index Queue Item could not be found by Record UID: ' . $recordUid,
                        'Indexing Failed',
                        ContextualFeedbackSeverity::ERROR,
                    );
                }
            } else {
                $this->addFlashMessage(
                    'Solr Site object could not be retrieved by RootPageUid: ' . $rootPageUid,
                    'Indexing Failed',
                    ContextualFeedbackSeverity::ERROR,
                );
            }
        }

        return $this->redirect(
            'showIndexQueue',
            'Solr',
            'jwtools2',
            [
                'rootPageUid' => $rootPageUid,
                'configurationName' => $configurationName,
                'languageUid' => $languageUid,
            ],
        );
    }

    public function showClearIndexFormAction(int $rootPageUid): ResponseInterface
    {
        $site = $this->solrRepository->findByRootPage($rootPageUid);
        if (!$site instanceof Site) {
            $this->addFlashMessage(
                $rootPageUid . ' is no valid RootPage UID',
                'Invalid RootPage UID',
                ContextualFeedbackSeverity::WARNING,
            );
            return $this->redirect('list');
        }

        // Live summary and submit guard. The NotEmpty validation of
        // clearIndexAction() stays as server-side fallback.
        $this->pageRenderer->loadJavaScriptModule('@jweiland/jwtools2/clear-index-form.js');
        $this->moduleTemplate->assign('site', $site);
        $this->moduleTemplate->assign(
            'enabledConfigurationNames',
            $site->getSolrConfiguration()->getEnabledIndexQueueConfigurationNames(),
        );

        return $this->moduleTemplate->renderResponse('Solr/ShowClearIndexForm');
    }

    #[Extbase\Validate(['validator' => 'NotEmpty', 'param' => 'configurationNames'])]
    #[Extbase\Validate(['validator' => 'NotEmpty', 'param' => 'clear'])]
    public function clearIndexAction(int $rootPageUid, array $configurationNames, array $clear): ResponseInterface
    {
        /** @var SolrService $solrService */
        $solrService = GeneralUtility::makeInstance(SolrService::class);
        $site = $this->solrRepository->findByRootPage($rootPageUid);
        if ($site instanceof Site) {
            foreach ($configurationNames as $configurationName) {
                $solrService->clearIndexByType($site, $clear, $configurationName);
            }

            $this->addFlashMessage(
                'We successfully have cleared the index of Site: "' . $site->getTitle() . '"',
                'Index cleared',
            );
            return $this->redirect('list');
        } else {
            $this->addFlashMessage(
                "We haven't found a Site with RootPage UID: " . $rootPageUid,
                'Site not found',
                ContextualFeedbackSeverity::WARNING,
            );
        }

        return $this->moduleTemplate->renderResponse('Solr/ClearIndex');
    }

    /**
     * Show a form to clear full index
     */
    public function showClearFullIndexFormAction(): ResponseInterface
    {
        // Selection guard with live summary, plus the sequential clearing per root page
        $this->pageRenderer->loadJavaScriptModule('@jweiland/jwtools2/clear-index-form.js');
        $this->pageRenderer->loadJavaScriptModule('@jweiland/jwtools2/clear-full-index.js');
        $this->pageRenderer->addInlineLanguageLabelFile(
            'EXT:jwtools2/Resources/Private/Language/locallang.xlf',
            'mod.solr.js.',
        );
        $sites = $this->sortSitesByRootPageUid($this->solrRepository->findAllAvailableSites());

        $this->moduleTemplate->assign('sites', $sites);
        $this->moduleTemplate->assign('configurationNamesOfAllSites', $this->getEnabledConfigurationNamesOfSites($sites));

        return $this->moduleTemplate->renderResponse('Solr/ShowClearFullIndexForm');
    }

    protected function getIndexQueueItem(int $rootPageUid, string $configurationName, int $recordUid): ?Item
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('tx_solr_indexqueue_item');
        $indexQueueItem = $queryBuilder
            ->select('*')
            ->from('tx_solr_indexqueue_item')
            ->where(
                $queryBuilder->expr()->eq(
                    'root',
                    $queryBuilder->createNamedParameter($rootPageUid, Connection::PARAM_INT),
                ),
                $queryBuilder->expr()->eq(
                    'indexing_configuration',
                    $queryBuilder->createNamedParameter($configurationName),
                ),
                $queryBuilder->expr()->eq(
                    'item_uid',
                    $queryBuilder->createNamedParameter($recordUid, Connection::PARAM_INT),
                ),
            )
            ->executeQuery()
            ->fetchAssociative();

        if ($indexQueueItem === false) {
            return null;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($indexQueueItem['item_type']);
        $tableRecord = $queryBuilder
            ->select('*')
            ->from($indexQueueItem['item_type'])
            ->where(
                $queryBuilder->expr()->eq(
                    'uid',
                    $queryBuilder->createNamedParameter($recordUid, Connection::PARAM_INT),
                ),
            )
            ->executeQuery()
            ->fetchAssociative();

        if ($tableRecord === false) {
            return null;
        }

        return GeneralUtility::makeInstance(
            Item::class,
            $indexQueueItem,
            $tableRecord,
        );
    }

    protected function indexItem(Item $item, TypoScriptConfiguration $configuration): bool
    {
        $indexer = $this->getIndexerByItem($item->getIndexingConfigurationName(), $configuration);

        $itemIndexed = $indexer->index($item);

        // update IQ item so that the IQ can determine what's been indexed already
        if ($itemIndexed) {
            $indexQueue = GeneralUtility::makeInstance(Queue::class);
            $indexQueue->updateIndexTimeByItem($item);
        }

        // needed since TYPO3 7.5
        GeneralUtility::flushInternalRuntimeCaches();

        return $itemIndexed;
    }

    /**
     * A factory method to get an indexer depending on an item's configuration.
     * By default, all items are indexed using the default indexer
     * (ApacheSolrForTypo3\Solr\IndexQueue\Indexer) coming with EXT:solr. Pages by default are
     * configured to be indexed through a dedicated indexer
     * (ApacheSolrForTypo3\Solr\IndexQueue\PageIndexer). In all other cases a dedicated indexer
     * can be specified through TypoScript if needed.
     */
    protected function getIndexerByItem(string $indexingConfigurationName, TypoScriptConfiguration $configuration): Indexer
    {
        $indexerClass = $configuration->getIndexQueueIndexerByConfigurationName($indexingConfigurationName);
        $indexerConfiguration = $configuration->getIndexQueueIndexerConfigurationByConfigurationName(
            $indexingConfigurationName,
        );

        $indexer = GeneralUtility::makeInstance($indexerClass, $indexerConfiguration);
        if (!($indexer instanceof Indexer)) {
            throw new \RuntimeException(
                'The indexer class "' . $indexerClass . '" for indexing configuration "' . $indexingConfigurationName . '" is not a valid indexer. Must be a subclass of ApacheSolrForTypo3\Solr\IndexQueue\Indexer.',
                1260463206,
            );
        }

        return $indexer;
    }

    protected function renderDocHeader(): void
    {
        /** @var SolrDocHeader $docHeader */
        $docHeader = GeneralUtility::makeInstance(
            SolrDocHeader::class,
            $this->request,
            $this->moduleTemplate,
            $this->iconFactory,
            $this->uriBuilder,
        );
        $docHeader->renderDocHeader();
    }

    protected function checkSchedulerTaskConfig(): void
    {
        if (!$this->schedulerRepository->findSolrSchedulerTask()) {
            $this->addFlashMessage(
                'No or wrong scheduler task UID configured in ExtensionManager Configuration of jwtools2',
                'Missing or wrong configuration',
                ContextualFeedbackSeverity::WARNING,
            );
        }
    }
}
