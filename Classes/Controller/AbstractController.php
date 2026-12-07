<?php

declare(strict_types=1);

/*
 * This file is part of the package jweiland/jwtools2.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

namespace JWeiland\Jwtools2\Controller;

use JWeiland\Jwtools2\Traits\InjectIconFactoryTrait;
use TYPO3\CMS\Backend\Module\ModuleInterface;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use TYPO3\CMS\Extbase\Reflection\ClassSchema\MethodParameter;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

/**
 * Class AbstractController
 */
abstract class AbstractController extends ActionController
{
    use InjectIconFactoryTrait;

    protected const LANGUAGE_FILE = 'LLL:EXT:jwtools2/Resources/Private/Language/locallang.xlf:';

    protected ModuleTemplate $moduleTemplate;

    public function __construct(
        protected readonly ModuleTemplateFactory $moduleTemplateFactory,
    ) {}

    /**
     * Initializes the view before invoking an action method.
     * Override this method to solve assign variables common for all actions
     * or prepare the view in another way before the action is called.
     */
    protected function initializeAction(): void
    {
        $this->moduleTemplate = $this->moduleTemplateFactory->create($this->request);
        $this->moduleTemplate->assign('extConf', $this->getExtensionConfiguration());
        $this->addShortcutButton();
    }

    protected function getExtensionConfiguration(): array
    {
        $extensionConfiguration = GeneralUtility::makeInstance(ExtensionConfiguration::class)->get('jwtools2');

        return is_array($extensionConfiguration) ? $extensionConfiguration : [];
    }

    /**
     * Actions which must not be bookmarked themselves (because they modify
     * data) can be mapped to a safe action showing the related view.
     * Override in concrete controllers if needed.
     *
     * @return array<string, string> Map of "actionName" => "shortcutActionName"
     */
    protected function getShortcutActionMapping(): array
    {
        return [];
    }

    /**
     * Adds the "Share" dropdown (create bookmark / copy URL) to the DocHeader.
     * Route and arguments point to the exact Extbase sub-route of the
     * current controller/action incl. its request arguments.
     */
    protected function addShortcutButton(): void
    {
        $moduleIdentifier = $this->getModuleIdentifier();
        if ($moduleIdentifier === '') {
            return;
        }

        $controllerName = $this->request->getControllerName();
        $actionName = $this->getShortcutActionName();
        $parameters = $this->getShortcutActionParameters($actionName);

        $buttonBar = $this->moduleTemplate->getDocHeaderComponent()->getButtonBar();
        $shortcutButton = $buttonBar->makeShortcutButton()
            ->setRouteIdentifier($moduleIdentifier . '.' . $controllerName . '_' . $actionName)
            ->setArguments($this->getShortcutArguments($parameters))
            ->setDisplayName($this->getShortcutDisplayName($controllerName, $actionName, $parameters));

        $buttonBar->addButton($shortcutButton, ButtonBar::BUTTON_POSITION_RIGHT);
    }

    protected function getModule(): ?ModuleInterface
    {
        $module = $this->request->getAttribute('module');

        return $module instanceof ModuleInterface ? $module : null;
    }

    protected function getModuleIdentifier(): string
    {
        return $this->getModule()?->getIdentifier() ?? '';
    }

    protected function getShortcutActionName(): string
    {
        $actionName = $this->request->getControllerActionName();

        return $this->getShortcutActionMapping()[$actionName] ?? $actionName;
    }

    /**
     * @return array<string, MethodParameter>
     */
    protected function getShortcutActionParameters(string $actionName): array
    {
        $classSchema = $this->reflectionService->getClassSchema(static::class);
        $methodName = $actionName . 'Action';

        return $classSchema->hasMethod($methodName) ? $classSchema->getMethod($methodName)->getParameters() : [];
    }

    /**
     * Collects the raw request values of all action parameters, so that the
     * bookmark/URL reopens the same view (e.g. root page, filters, page).
     *
     * @param array<string, MethodParameter> $parameters
     * @return array<string, mixed>
     */
    protected function getShortcutArguments(array $parameters): array
    {
        $arguments = [];
        foreach ($parameters as $parameterName => $_) {
            if (!$this->request->hasArgument($parameterName)) {
                continue;
            }

            $value = $this->request->getArgument($parameterName);
            if (is_scalar($value) || is_array($value)) {
                $arguments[$parameterName] = $value;
            }
        }

        return $arguments;
    }

    /**
     * @param array<string, MethodParameter> $parameters
     */
    protected function getShortcutDisplayName(string $controllerName, string $actionName, array $parameters): string
    {
        $moduleTitle = (string)LocalizationUtility::translate($this->getModule()?->getTitle() ?? '');

        $viewTitle = LocalizationUtility::translate(
            self::LANGUAGE_FILE . 'shortcut.' . $controllerName . '.' . $actionName,
            null,
            $this->getShortcutLabelArguments($parameters),
        ) ?? $controllerName . ' ' . $actionName;

        return (string)LocalizationUtility::translate(
            self::LANGUAGE_FILE . 'shortcut.displayName',
            null,
            [$moduleTitle !== '' ? $moduleTitle : 'JW Tools', $viewTitle],
        );
    }

    /**
     * Returns the values of all action parameters in method signature order
     * to be used as sprintf arguments in the localized view title.
     *
     * @param array<string, MethodParameter> $parameters
     * @return array<int, string>
     */
    protected function getShortcutLabelArguments(array $parameters): array
    {
        $labelArguments = [];
        foreach ($parameters as $parameterName => $parameter) {
            $value = $this->request->hasArgument($parameterName)
                ? $this->request->getArgument($parameterName)
                : ($parameter->hasDefaultValue() ? $parameter->getDefaultValue() : '');
            $labelArguments[] = is_scalar($value) ? (string)$value : '';
        }

        return $labelArguments;
    }
}
