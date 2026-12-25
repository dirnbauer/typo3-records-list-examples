<?php

declare(strict_types=1);

namespace Webconsulting\RecordsListExamples\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\EventDispatcher\NoopEventDispatcher;
use TYPO3\CMS\Core\TypoScript\AST\AstBuilder;
use TYPO3\CMS\Core\TypoScript\AST\Node\RootNode;
use TYPO3\CMS\Core\TypoScript\Tokenizer\LossyTokenizer;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Webconsulting\RecordsListExamples\Tests\Support\ExtensionPaths;

/**
 * Guards Configuration/page.tsconfig structural integrity: views are appended
 * via addToList, every registered view has valid labels, a Core icon, an
 * existing template and stylesheet, and a consistent column configuration.
 */
final class PageTsconfigTest extends TestCase
{
    private const string TSCONFIG_FILE = 'Configuration/page.tsconfig';
    private const string OWN_DOMAIN = 'records_list_examples.messages';
    private const array BUILTIN_VIEWS = ['list', 'grid', 'compact', 'teaser'];

    #[Test]
    public function exampleViewsAreAppendedToTheAllowedViewsOfRecordsListTypes(): void
    {
        $types = $this->types();
        $allowed = GeneralUtility::trimExplode(',', $this->string($this->viewModeConfig()['allowed'] ?? null), true);

        self::assertNotSame([], $types);
        self::assertSame(array_keys($types), $allowed, 'addToList() must match the registered example view types.');
        self::assertStringContainsString(
            'allowed := addToList(',
            ExtensionPaths::read(self::TSCONFIG_FILE),
            'Assigning the list would drop built-in views that records_list_types adds later.',
        );
    }

    #[Test]
    public function allowedViewsAppendedOnTopOfTheParentListYieldEveryView(): void
    {
        $parentAllowed = 'mod.web_list.viewMode.allowed = ' . implode(',', self::BUILTIN_VIEWS) . "\n";
        $allowed = $this->viewModeConfig($parentAllowed)['allowed'] ?? null;

        self::assertSame(
            implode(',', array_merge(self::BUILTIN_VIEWS, array_keys($this->types()))),
            $allowed,
        );
    }

    #[Test]
    public function everyRegisteredViewHasValidLabelsCoreIconExistingAssetsAndConsistentColumns(): void
    {
        $coreIcons = ExtensionPaths::coreIconIdentifiers();

        foreach ($this->types() as $viewId => $config) {
            self::assertSame(self::OWN_DOMAIN . ':viewMode.' . $viewId, $config['label'] ?? null, $viewId);
            self::assertSame(self::OWN_DOMAIN . ':viewMode.' . $viewId . '.description', $config['description'] ?? null, $viewId);

            $icon = $this->string($config['icon'] ?? null);
            self::assertContains($icon, $coreIcons, $viewId . ': "' . $icon . '" is not a TYPO3 Core icon.');

            $template = $this->string($config['template'] ?? null);
            self::assertNotSame('', $template, $viewId . ': template must be set.');

            $itemsPerPage = $this->string($config['itemsPerPage'] ?? null);
            self::assertMatchesRegularExpression('/^[1-9]\d*$/', $itemsPerPage, $viewId . ': itemsPerPage must be a positive integer.');

            $columnsFromTca = $config['columnsFromTCA'] ?? null;
            self::assertContains($columnsFromTca, ['0', '1'], $viewId . ' must decide between TCA columns and displayColumns.');
            if ($columnsFromTca === '0') {
                self::assertNotSame('', $this->string($config['displayColumns'] ?? null), $viewId . ' must list displayColumns when columnsFromTCA is off.');
            } else {
                self::assertArrayNotHasKey('displayColumns', $config, $viewId . ': displayColumns is ignored while columnsFromTCA is on.');
            }

            $css = $this->string($config['css'] ?? null);
            self::assertFileExists(ExtensionPaths::resolve($css), $viewId . ': stylesheet missing.');

            $templateRootPath = $this->string($config['templateRootPath'] ?? null);
            if ($templateRootPath !== '') {
                self::assertSame('EXT:records_list_examples/Resources/Private/Backend/Templates/', $templateRootPath, $viewId);
                self::assertSame('EXT:records_list_examples/Resources/Private/Backend/Partials/', $config['partialRootPath'] ?? null, $viewId);
                self::assertFileExists(ExtensionPaths::resolve($templateRootPath) . $template . '.html', $viewId . ': template missing.');
            } else {
                self::assertArrayNotHasKey('partialRootPath', $config, $viewId . ' reuses built-in partials and must not override the partial root.');
                self::assertFileExists(
                    ExtensionPaths::package(ExtensionPaths::PARENT_PACKAGE) . '/Resources/Private/Templates/' . $template . '.html',
                    $viewId . ': built-in template missing.',
                );
            }
        }
    }

    #[Test]
    public function usesTranslationDomainsAndTheCurrentAllowedOption(): void
    {
        $tsconfig = ExtensionPaths::read(self::TSCONFIG_FILE);

        self::assertStringNotContainsString('allowedViews', $tsconfig, 'mod.web_list.allowedViews is deprecated since records_list_types 1.1.0.');
        self::assertStringNotContainsString('LLL:', $tsconfig, 'Labels must use the translation domain syntax.');
    }

    /**
     * @return array<string, array<string, mixed>> view id => options without trailing dots
     */
    private function types(): array
    {
        $rawTypes = $this->viewModeConfig()['types.'] ?? null;
        self::assertIsArray($rawTypes);

        $types = [];
        foreach ($rawTypes as $key => $config) {
            if (!is_string($key) || !is_array($config)) {
                continue;
            }
            $options = [];
            foreach ($config as $optionKey => $value) {
                $options[(string)$optionKey] = $value;
            }
            $types[rtrim($key, '.')] = $options;
        }

        return $types;
    }

    /**
     * Parses the shipped TSconfig, optionally on top of TSconfig that
     * records_list_types contributes before it.
     *
     * @return array<mixed> the parsed mod.web_list.viewMode branch
     */
    private function viewModeConfig(string $parentTsConfig = ''): array
    {
        $tokenizer = new LossyTokenizer();
        $builder = new AstBuilder(new NoopEventDispatcher());
        $ast = $builder->build($tokenizer->tokenize($parentTsConfig), new RootNode());
        $ast = $builder->build($tokenizer->tokenize(ExtensionPaths::read(self::TSCONFIG_FILE)), $ast);

        $tsConfig = $ast->toArray();
        $mod = $tsConfig['mod.'] ?? null;
        self::assertIsArray($mod);
        $webList = $mod['web_list.'] ?? null;
        self::assertIsArray($webList);
        $viewMode = $webList['viewMode.'] ?? null;
        self::assertIsArray($viewMode);

        return $viewMode;
    }

    private function string(mixed $value): string
    {
        return is_scalar($value) ? (string)$value : '';
    }
}
