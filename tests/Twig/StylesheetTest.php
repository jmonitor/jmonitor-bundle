<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class StylesheetTest extends TestCase
{
    private const DARK = ['.jm'];
    private const LIGHT = ['.jm[data-jm-theme="light"]', '[data-bs-theme="light"] .jm[data-jm-theme="auto"]'];
    private const HOST_ANCESTORS = ['[data-bs-theme="light"] '];
    private const UNDER_JM = '/^(?:body)?\.jm(?![a-z0-9_])/i';
    private const ON_JM = '/^(?:\.jm|\.jm\[[^\]]+\]|body\.jm)$/';
    private const COLOUR = '/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?)\(/i';
    private const STANDALONE_LAYOUT_TAGS = ['html', 'head', 'meta', 'title', 'link', 'script', 'body'];
    private const DRAWING_TAGS = ['svg', 'defs', 'linearGradient', 'stop', 'rect', 'line', 'polyline', 'circle', 'path', 'text'];
    private const BADGE = '/\\.jm-(?:tag|mark|method)(?:--[a-z]+)?(?![a-z0-9_-])/';
    private const BADGE_SIZING = ['padding', 'border-radius', 'font-size', 'font-weight', 'letter-spacing', 'line-height', 'height', 'min-height', 'display'];
    private const TAGS_WITHOUT_BOX_DEFAULTS = ['template', 'section', 'article', 'nav', 'form', 'label', 'strong', 'time', 'wbr'];

    public function testTheParserReadsTopLevelMediaAndKeyframeRules(): void
    {
        $rules = self::rules();

        static::assertContains('.jm-live[data-jm-live-state="live"]', self::selectorsIn($rules, null));
        static::assertContains('.jm-toolbar', self::selectorsIn($rules, '@media (max-width: 720px)'));
        static::assertContains('to', self::selectorsIn($rules, '@keyframes jm-live-progress'));
    }

    public function testEverySelectorLivesUnderJm(): void
    {
        $selectors = [];
        foreach (self::rules() as $rule) {
            if (!$rule['keyframes']) {
                array_push($selectors, ...$rule['selectors']);
            }
        }

        static::assertNotEmpty($selectors);
        foreach ($selectors as $selector) {
            static::assertMatchesRegularExpression(self::UNDER_JM, self::withoutHostAncestor($selector));
        }
    }

    public function testTheEasyAdminSheetOnlyStylesTheEasyAdminPageWithTheColoursOfEasyAdmin(): void
    {
        $rules = self::rules('jmonitor-easyadmin.css');

        static::assertNotEmpty($rules);
        foreach ($rules as $rule) {
            static::assertNull($rule['at']);
            foreach ($rule['selectors'] as $selector) {
                if ($selector === '.content-header-title:has(+ .jm--beside-title)') {
                    continue;
                }
                static::assertMatchesRegularExpression('/^(?:\.jm\.jm--easyadmin\[data-jm-theme\]$|\.jm--easyadmin(?: |\.jm--beside-title$))/', $selector);
            }
            foreach ($rule['declarations'] as [$property, $value]) {
                static::assertDoesNotMatchRegularExpression(self::COLOUR, $value, implode(', ', $rule['selectors']) . ' { ' . $property . ' }');
            }
        }
    }

    #[TestWith(['[data-bs-theme="light"] .jm[data-jm-theme="auto"]', true])]
    #[TestWith(['[data-bs-theme="dark"] .jm[data-jm-theme="auto"]', false])]
    #[TestWith(['.sidebar .jm', false])]
    #[TestWith(['.sidebar .jm[data-jm-theme="auto"]', false])]
    #[TestWith(['[data-bs-theme="light"] .sidebar .jm', false])]
    public function testOnlyTheBootstrapLightModeMayBeAnAncestorOfJm(string $selector, bool $accepted): void
    {
        $selector = self::withoutHostAncestor($selector);

        static::assertSame($accepted, preg_match(self::UNDER_JM, $selector) === 1);
        static::assertSame($accepted, preg_match(self::ON_JM, $selector) === 1);
    }

    public function testTheLightThemeAlsoAppliesWhenTheHostIsInLightMode(): void
    {
        $rules = array_filter(self::rules(), static fn(array $rule): bool => \in_array(['color-scheme', 'light'], $rule['declarations'], true));

        static::assertSame([self::LIGHT], array_column(array_values($rules), 'selectors'));
    }

    public function testCustomPropertiesAreOnlySetOnJm(): void
    {
        $count = 0;
        foreach (self::rules() as $rule) {
            foreach ($rule['declarations'] as [$property]) {
                if (!str_starts_with($property, '--')) {
                    continue;
                }

                ++$count;
                foreach ($rule['selectors'] as $selector) {
                    static::assertMatchesRegularExpression(self::ON_JM, self::withoutHostAncestor($selector), $property);
                }
            }
        }

        static::assertGreaterThan(0, $count);
    }

    public function testNoColourIsWrittenOutsideTheTwoThemes(): void
    {
        foreach (self::rules() as $rule) {
            $theme = $rule['at'] === null && \in_array($rule['selectors'], [self::DARK, self::LIGHT], true);

            foreach ($rule['declarations'] as [$property, $value]) {
                if ($theme && str_starts_with($property, '--jm-')) {
                    continue;
                }

                static::assertDoesNotMatchRegularExpression(self::COLOUR, $value, implode(', ', $rule['selectors']) . ' { ' . $property . ' }');
            }
        }
    }

    public function testTheLightThemeRedefinesEveryColourOfTheDarkOne(): void
    {
        $dark = array_keys(array_filter(self::theme(self::DARK), static fn(string $value): bool => preg_match(self::COLOUR, $value) === 1));
        $light = array_keys(self::theme(self::LIGHT));
        sort($dark);
        sort($light);

        static::assertContains('--jm-bg', $dark);
        static::assertSame($dark, $light);
    }

    public function testTheLightThemeKeepsTextReadable(): void
    {
        $light = self::theme(self::LIGHT);
        $background = self::colour($light['--jm-bg'] ?? '');

        static::assertSame(1.0, $background[3], 'The light background is opaque');
        foreach (['--jm-text', '--jm-muted', '--jm-faint'] as $name) {
            $contrast = self::contrast(self::over(self::colour($light[$name] ?? ''), $background), $background);
            static::assertGreaterThanOrEqual(4.5, $contrast, $name);
        }
    }

    public function testEveryLiveStateIsDrawnWithColoursOfBothThemes(): void
    {
        $dark = self::theme(self::DARK);
        $light = self::theme(self::LIGHT);

        foreach (['live', 'paused', 'failed'] as $state) {
            $declarations = self::declarationsOf('.jm-live[data-jm-live-state="' . $state . '"]', null);
            $properties = array_column($declarations, 0);

            static::assertContains('border-color', $properties, $state);
            static::assertContains('background', $properties, $state);
            foreach ($declarations as [$property, $value]) {
                preg_match_all('/var\((--jm-[a-z0-9-]+)\)/', $value, $variables);
                foreach ($variables[1] as $variable) {
                    static::assertArrayHasKey($variable, $dark, $state . ' ' . $property);
                    static::assertArrayHasKey($variable, $light, $state . ' ' . $property);
                }
            }
        }

        foreach (['live', 'paused'] as $state) {
            static::assertContains(['background', 'var(--jm-surface)'], self::declarationsOf('.jm-live[data-jm-live-state="' . $state . '"]', null), 'only a failure has a ground of its own');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function liveStates(): iterable
    {
        yield 'live' => ['live'];
        yield 'paused' => ['paused'];
        yield 'failed' => ['failed'];
    }

    #[DataProvider('liveStates')]
    public function testNoRuleHidesTheWordOfTheLiveButton(string $state): void
    {
        $chain = array_map(self::compound(...), ['div.jm', 'div.jm-header', 'div.jm-header__inner', 'div.jm-toolbar', 'button.jm-live[data-jm-live-toggle][data-jm-live-state="' . $state . '"]', 'span.jm-live__word[data-jm-live-word]']);
        $hiding = [['display', 'none'], ['visibility', 'hidden'], ['font-size', '0'], ['font-size', '0px']];

        foreach (self::rules() as $rule) {
            if ($rule['keyframes'] || array_filter($rule['declarations'], static fn(array $declaration): bool => \in_array($declaration, $hiding, true)) === []) {
                continue;
            }

            foreach ($rule['selectors'] as $selector) {
                $parts = self::split((string) preg_replace('/\s*([>+~])\s*/', ' $1 ', $selector), ' ');
                static::assertFalse(self::selectorMatches($parts, $chain), $selector . ' hides the word in ' . ($rule['at'] ?? 'every case'));
            }
        }
    }

    public function testTheLiveButtonKeepsItsLookUnderAHost(): void
    {
        $properties = array_column(self::declarationsOf('.jm-live', null), 0);

        foreach (['font', 'margin', 'border', 'border-radius', 'background', 'color', 'cursor', 'appearance', 'line-height', 'text-transform', 'min-height'] as $property) {
            static::assertContains($property, $properties);
        }
    }

    public function testTheLiveProgressDoesNotMoveUnderReducedMotion(): void
    {
        static::assertContains(['display', 'none'], self::declarationsOf('.jm-live__progress', '@media (prefers-reduced-motion: reduce)'));
        static::assertContains(['animation', 'jm-live-progress 10s linear forwards'], self::declarationsOf('.jm-live[data-jm-live-state="live"] .jm-live__progress', null));
    }

    public function testForcedColorsKeepABorderOnTheLiveButton(): void
    {
        static::assertContains(['border-color', 'ButtonText'], self::declarationsOf('.jm-live', '@media (forced-colors: active)'));
    }

    public function testForcedColorsCoverTheMarks(): void
    {
        $rules = array_filter(self::rules(), static fn(array $rule): bool => $rule['at'] === '@media (forced-colors: active)');

        foreach (['.jm-mark' => ['CanvasText']] as $block => $colours) {
            foreach ($colours as $colour) {
                $found = array_filter($rules, static fn(array $rule): bool => array_filter($rule['selectors'], static fn(string $selector): bool => str_contains($selector, $block)) !== []
                    && array_filter($rule['declarations'], static fn(array $declaration): bool => str_contains($declaration[1], $colour)) !== []);

                static::assertNotEmpty($found, $block . ' ' . $colour);
            }
        }
    }

    public function testTheCountersAreOneFramedButtonThatAnswersTheHoverAndStaysMarkedWhileItsListIsOpen(): void
    {
        $toggle = array_column(self::declarationsOf('.jm .jm-raised__toggle', null), 1, 0);

        static::assertSame(['1px solid var(--jm-border)', 'var(--jm-control-radius)', 'pointer'], [$toggle['border'], $toggle['border-radius'], $toggle['cursor']]);
        static::assertSame([['background', 'var(--jm-surface-strong)']], self::declarationsOf('.jm .jm-raised__toggle:hover', null));
        static::assertSame([['background', 'var(--jm-surface-strong)']], self::declarationsOf('.jm .jm-raised[data-jm-open] .jm-raised__toggle', null));
        static::assertSame([['gap', '6px'], ['padding-inline', '8px']], self::declarationsOf('.jm .jm-raised__toggle', '@media (max-width: 400px)'), 'Live keeps its word down to 360 px under EasyAdmin');
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-raised__chevron', '@media (max-width: 400px)'));
        $easyAdmin = array_values(array_filter(self::rules('jmonitor-easyadmin.css'), static fn(array $rule): bool => \in_array('.jm--easyadmin .jm-raised__toggle:hover', $rule['selectors'], true)));
        static::assertSame([['background', 'var(--button-default-light-hover-bg)']], $easyAdmin[0]['declarations'] ?? null, 'the hover of a button of EasyAdmin');
        static::assertStringContainsString("toggleAttribute('data-jm-open', event.newState === 'open')", (string) file_get_contents(__DIR__ . '/../../public/jmonitor.js'));
    }

    public function testForcedColorsTellAFailedLiveButtonFromAnActiveOne(): void
    {
        $rules = array_filter(self::rules(), static fn(array $rule): bool => $rule['at'] === '@media (forced-colors: active)'
            && \in_array(['border-style', 'dashed'], $rule['declarations'], true));
        $selectors = array_merge(...array_column(array_values($rules), 'selectors'));

        static::assertContains('.jm-live[data-jm-live-state="failed"]', $selectors);
        static::assertNotContains('.jm-live', $selectors);
        static::assertNotContains('.jm-live[data-jm-live-state="live"]', $selectors);
    }

    public function testAStateIsSpacedOnlyFromABlockThatFollowsIt(): void
    {
        $margins = static function (string $selector): array {
            $found = [];
            foreach (self::rules() as $rule) {
                if (\in_array($selector, $rule['selectors'], true)) {
                    array_push($found, ...array_filter($rule['declarations'], static fn(array $declaration): bool => str_starts_with($declaration[0], 'margin')));
                }
            }

            return $found;
        };

        static::assertSame([], $margins('.jm-state'));
        static::assertSame([['margin-bottom', '20px']], $margins('.jm-state:has(+ :not(.jm-rest):not(template))'));
        static::assertContains(['margin-top', '20px'], $margins('.jm .jm-rest'));
    }

    public function testAnAnchorStopsJustUnderTheHeaderWhoseRowNeverWraps(): void
    {
        $margins = [];
        foreach ([null, '@media (max-width: 720px)'] as $at) {
            $margins[] = array_column(self::declarationsOf('body.jm .jm-part', $at), 1, 0)['scroll-margin-top'] ?? null;
        }

        static::assertSame(['133px', '16px'], $margins, 'the header measures 112 px above 720 px, its brand and its toolbar on one row');
        static::assertContains(['margin-left', 'auto'], self::declarationsOf('.jm-toolbar', null), 'the toolbar stands at the end of the row of the brand');
        static::assertSame([], array_values(array_filter(self::rules(), static fn(array $rule): bool => $rule['at'] === '@media (max-width: 1080px)')), 'nothing of the header moves before 720 px');
    }

    public function testOnANarrowScreenTheHeaderScrollsAwayAndAnAnchorOnlyKeepsAGutterAboveItsTitle(): void
    {
        static::assertContains(['position', 'sticky'], self::declarationsOf('body.jm .jm-header', null));
        static::assertSame([['position', 'static']], self::declarationsOf('body.jm .jm-header', '@media (max-width: 720px)'), 'the header would hide most of a phone');
        static::assertSame([['scroll-margin-top', '16px']], self::declarationsOf('body.jm .jm-part', '@media (max-width: 720px)'));
        static::assertSame([], self::declarationsOf('body.jm .jm-part', '@media (max-width: 560px)'), 'no header to stay clear of under 720 pixels');
    }

    public function testNothingInTheToolbarTakesABlockMarginFromTheHost(): void
    {
        static::assertContains(['margin-block', '0'], self::declarationsOf('.jm-toolbar > *', null));
    }

    public function testAnIconKeepsItsSizeInItsCard(): void
    {
        static::assertSame([['flex', 'none']], self::declarationsOf('.jm-icon', null));
        static::assertSame([['width', '16px'], ['height', '16px']], self::declarationsOf('.jm-icon--line', null));
        static::assertSame([['width', '18px'], ['height', '18px']], self::declarationsOf('.jm-icon--logo', null));
    }

    public function testTheCardsKeepTheirWordsReadable(): void
    {
        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $page = self::colour($theme['--jm-bg'] ?? '');
            $rest = self::colour($theme['--jm-flat-strong-bg'] ?? '');
            $current = self::over(self::colour($theme['--jm-segment-active-bg'] ?? ''), $page);

            static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme['--jm-muted'] ?? ''), $rest), implode(', ', $selectors));
            static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme['--jm-text-strong'] ?? ''), $current), implode(', ', $selectors));
            static::assertGreaterThanOrEqual(3.0, self::contrast(self::colour($theme['--jm-faint'] ?? ''), $rest), implode(', ', $selectors));
            static::assertGreaterThanOrEqual(3.0, self::contrast(self::colour($theme['--jm-primary-light'] ?? ''), $current), implode(', ', $selectors));
        }
    }

    public function testTheWordLiveIsReadableOnItsButton(): void
    {
        static::assertContains(['color', 'var(--jm-ok-text)'], self::declarationsOf('.jm-live[data-jm-live-state="live"] .jm-live__word', null));

        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $background = self::over(self::colour($theme['--jm-ok-bg'] ?? ''), self::colour($theme['--jm-bg'] ?? ''));

            static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme['--jm-ok-text'] ?? ''), $background), implode(', ', $selectors));
        }
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function navigationLinks(): iterable
    {
        $header = ['div.jm', 'div.jm-header', 'div.jm-header__inner'];

        yield 'brand' => [[...$header, 'a.jm-brand'], 'var(--jm-text-strong)'];
    }

    /**
     * @param list<string> $chain the element and its ancestors, outermost first
     */
    #[DataProvider('navigationLinks')]
    public function testALinkOfTheNavigationIsMutedUnlessItIsCurrent(array $chain, string $colour): void
    {
        static::assertSame($colour, self::colourOf(array_map(self::compound(...), $chain)));
    }

    public function testEveryTagOfTheTemplatesHasItsBrowserDefaultsRestatedForHostPages(): void
    {
        $restated = [];
        foreach (self::rules() as $rule) {
            if ($rule['at'] !== null) {
                continue;
            }

            foreach ($rule['selectors'] as $selector) {
                if (preg_match('/^\.jm :where\(([a-z0-9, ]+)\)$/', $selector, $match) === 1) {
                    array_push($restated, ...array_map(trim(...), explode(',', $match[1])));
                } elseif (preg_match('/^\.jm ([a-z0-9]+)$/', $selector, $match) === 1 && \in_array(['margin', '0'], $rule['declarations'], true)) {
                    $restated[] = $match[1];
                }
            }
        }

        $used = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../templates/dashboard', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.html.twig')) {
                preg_match_all('/<([a-zA-Z][a-zA-Z0-9]*)/', (string) file_get_contents($file->getPathname()), $matches);
                array_push($used, ...$matches[1]);
            }
        }

        static::assertNotEmpty($used);
        $needNothing = [...self::STANDALONE_LAYOUT_TAGS, ...self::DRAWING_TAGS, ...self::TAGS_WITHOUT_BOX_DEFAULTS];
        foreach (array_unique($used) as $tag) {
            static::assertTrue(\in_array($tag, $restated, true) || \in_array($tag, $needNothing, true), sprintf('<%s> is used by a template but its browser defaults are not restated under .jm.', $tag));
        }
    }

    public function testTheCellsOfATableAreStyledUnderJm(): void
    {
        $selectors = [];
        foreach (self::rules() as $rule) {
            array_push($selectors, ...$rule['selectors']);
        }

        foreach (['.jm-bar', '.jm-bar__fill', '.jm-bar__value', '.jm-split', '.jm-split__text', '.jm-split__part--php', '.jm-split__part--sql', '.jm-split__part--http', '.jm-tag', '.jm-tag--warn', '.jm-tag--bad', '.jm-legend', '.jm-legend__swatch--php'] as $class) {
            static::assertNotEmpty(array_filter($selectors, static fn(string $selector): bool => preg_match('/' . preg_quote($class, '/') . '(?![a-z0-9_-])/', $selector) === 1), $class);
        }
    }

    /**
     * @return iterable<string, array{list<string>, float}>
     */
    public static function themes(): iterable
    {
        yield 'dark' => [self::DARK, 2.5];
        yield 'light' => [self::LIGHT, 1.5];
    }

    /**
     * @param list<string> $selectors
     */
    #[DataProvider('themes')]
    public function testThePartsOfASplitAreToldApartByTheirLightness(array $selectors, float $sqlAndHttp): void
    {
        $theme = self::theme($selectors);
        $background = self::over(self::colour($theme['--jm-surface'] ?? ''), self::over(self::colour($theme['--jm-bg'] ?? ''), [255.0, 255.0, 255.0, 1.0]));
        $parts = [];

        foreach (['php', 'sql', 'http'] as $part) {
            $parts[$part] = self::colour($theme['--jm-part-' . $part] ?? '');
            static::assertSame(1.0, $parts[$part][3], $part);
            static::assertGreaterThanOrEqual(3.0, self::contrast($parts[$part], $background), $part . ' on the table');
        }

        static::assertGreaterThanOrEqual(1.5, self::contrast($parts['php'], $parts['sql']), 'PHP and SQL');
        static::assertGreaterThanOrEqual($sqlAndHttp, self::contrast($parts['sql'], $parts['http']), 'SQL and HTTP');
    }

    public function testForcedColorsKeepTheOutlineOfTheNewCells(): void
    {
        $at = '@media (forced-colors: active)';

        static::assertContains(['border', '1px solid CanvasText'], self::declarationsOf('.jm-bar svg', $at));
        static::assertContains(['border', '1px solid CanvasText'], self::declarationsOf('.jm-split svg', $at));
        static::assertContains(['stroke', 'Canvas'], self::declarationsOf('.jm-split__part', $at));
        static::assertContains(['border-color', 'CanvasText'], self::declarationsOf('.jm-tag', $at));
    }

    public function testForcedColorsKeepEachSwatchOfTheLegendInTheColourOfItsPart(): void
    {
        $at = '@media (forced-colors: active)';

        static::assertContains(['forced-color-adjust', 'none'], self::declarationsOf('.jm-legend__swatch', $at));
        foreach (['php', 'sql', 'http'] as $part) {
            $fill = array_column(self::declarationsOf('.jm-split__part--' . $part, $at), 1, 0)['fill'] ?? null;

            static::assertNotNull($fill, $part);
            static::assertContains(['background', $fill], self::declarationsOf('.jm-legend__swatch--' . $part, $at), $part);
        }
    }

    public function testARowHasAGroundOfItsOwnAndANestedRowIsIndentedWithoutOne(): void
    {
        static::assertSame([['background', 'var(--jm-flat-strong-bg)']], self::declarationsOf('.jm-table tbody tr > *', null));
        static::assertContains(['border-spacing', '0 4px'], self::declarationsOf('.jm-table', null), 'a gap, not a line, parts two rows');
        static::assertContains(['border-bottom', '1px solid GrayText'], self::declarationsOf('.jm-table tbody tr > *', '@media (forced-colors: active)'), 'forced colours take the ground of a row away');
        static::assertSame([['background', 'none']], self::declarationsOf('.jm-table tbody .jm-row--nested > *', null));
        static::assertSame([['padding-left', '36px']], self::declarationsOf('.jm-table tbody .jm-row--nested > :first-child', null));
    }

    public function testALongNameOfASectionTableWrapsInsteadOfWideningItsColumn(): void
    {
        static::assertSame([['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-table .jm-code', null));
        static::assertSame([['overflow-wrap', 'anywhere'], ['min-width', '140px']], self::declarationsOf('.jm-table .jm-col-user', null));
        static::assertSame([['min-width', '140px']], self::declarationsOf('.jm-table tbody th:has(> .jm-code)', null), 'A name that wraps keeps a column wide enough to be read.');
        static::assertSame([['white-space', 'nowrap']], self::declarationsOf('.jm-table:has(.jm-split) td:has(> .jm-tag)', null), 'The problems of a route stay on one line.');
    }

    public function testOnlyATableWithASplitTightensItsCells(): void
    {
        static::assertSame([['padding-left', '10px']], self::declarationsOf('.jm-table:has(.jm-split) :is(th, td):not(:first-child)', null));
        static::assertSame([['padding-right', '10px']], self::declarationsOf('.jm-table:has(.jm-split) :is(th, td):not(:last-child)', null));
        static::assertSame([['min-width', '220px'], ['white-space', 'nowrap']], self::declarationsOf('.jm-table:has(.jm-split) .jm-col-route', null));
        static::assertContains(['padding', '7px 12px'], self::declarationsOf('.jm-table td', null));
        static::assertContains(['min-width', '280px'], self::declarationsOf('.jm-col-route', null));
    }

    public function testARouteOfTheRoutesTableStaysOnOneLine(): void
    {
        $route = self::declarationsOf('.jm-table:has(.jm-split) .jm-route', null);

        foreach ([['display', 'inline-block'], ['overflow', 'hidden'], ['text-overflow', 'ellipsis'], ['overflow-wrap', 'normal']] as $declaration) {
            static::assertContains($declaration, $route);
        }
        static::assertContains(['white-space', 'nowrap'], self::declarationsOf('.jm-table:has(.jm-split) td:has(> .jm-tag)', null));
    }

    public function testTheTextOfASplitGetsMoreRoomOnAWideScreen(): void
    {
        static::assertContains(['max-width', '160px'], self::declarationsOf('.jm-split__text', null));
        static::assertSame([['max-width', '200px']], self::declarationsOf('.jm-split__text', '@media (min-width: 1440px)'));
    }

    public function testTheColumnOfTheRecordedQueriesIsNarrowerWithoutHas(): void
    {
        static::assertSame([['min-width', '360px']], self::declarationsOf('.jm-col-query', null));
        static::assertSame([['min-width', '320px']], self::declarationsOf('.jm-col-sql', null));
        static::assertSame([['min-width', '280px']], self::declarationsOf('.jm-col-query', '@media (max-width: 720px)'));
        static::assertSame([['min-width', '280px']], self::declarationsOf('.jm-col-sql', '@media (max-width: 720px)'));
        static::assertSame([['font-style', 'italic']], self::declarationsOf('.jm-table .jm-col-sql.jm-zero', null));
        static::assertSame([], self::declarationsOf('.jm-table:has(.jm-bar) .jm-col-query', null));
    }

    public function testTheWordsOfASplitStayInTheScrollingBoxOfItsTable(): void
    {
        static::assertContains(['position', 'relative'], self::declarationsOf('.jm-split', null));
    }

    public function testNoRuleIsLeftForThePillTheAlertsTheMapTheBoxesRunsOnOrThePlaces(): void
    {
        foreach ([...self::rules(), ...self::rules('jmonitor-easyadmin.css')] as $rule) {
            static::assertDoesNotMatchRegularExpression('/@container jm-(?:alerts|runs|map)\b/', (string) $rule['at']);
            foreach ($rule['selectors'] as $selector) {
                static::assertDoesNotMatchRegularExpression('/\.jm-(?:status(?:__(?:pill|dot))?|subbar|alerts?|map|box|runs|places?)(?![a-z0-9_-])/', $selector);
            }
        }
    }

    public function testTheParserReadsContainerRules(): void
    {
        static::assertContains('.jm [data-jm-far="3"] > .jm-digest', self::selectorsIn(self::rules(), '@container jm-digests (width >= 1464px)'));
    }

    public function testANarrowTableOfACardLeavesOutWhatIsSpare(): void
    {
        static::assertContains(['container-name', 'jm-rows'], self::declarationsOf('.jm-digest__scroll', null));
        static::assertContains(['display', 'none'], self::declarationsOf('.jm .jm-digest__table [data-jm-spare]', '@container jm-rows (width < 512px)'));
    }

    public function testNoClassOfAHeadingOfTheOverviewSetsAMarginTheResetWouldOverride(): void
    {
        static::assertSame([['margin', '0']], self::declarationsOf('.jm h2', null));
        static::assertSame([], array_filter(self::declarationsOf('.jm-heading__title', null), static fn(array $declaration): bool => str_starts_with($declaration[0], 'margin')));
    }

    public function testASectionIsOneCardWhoseTablesHaveNoFrameOfTheirOwn(): void
    {
        static::assertSame([['margin-top', '20px']], self::declarationsOf('.jm-part + .jm-part', null));
        static::assertSame([], self::declarationsOf('.jm-section + .jm-part', null), 'no screen shows both kinds of section');
        static::assertSame([], self::declarationsOf('.jm-part + .jm-section', null));
        static::assertSame([], self::declarationsOf('.jm-part', null), 'it takes the rules of the card it also is');
        static::assertSame([], self::declarationsOf('.jm-part__title', null), 'it takes the rules of the title of a card');
        static::assertSame([['gap', '0'], ['padding', '0']], self::declarationsOf('.jm .jm-part > .jm-part__body', null), 'its tables reach the edges of the card');
        static::assertSame([['margin', '6px var(--jm-card-gutter) 12px']], self::declarationsOf('.jm-part__body > :not(.jm-panel)', null), 'another block keeps the margins of the body of a card');
        static::assertSame([], self::declarationsOf('.jm-panel', null), 'outside a section, a table takes the rules of the card it also is');
    }

    public function testASortedNumericColumnOfALegendTableInATiledSectionKeepsRoomForItsArrow(): void
    {
        $selector = '.jm-part .jm-table.jm-table--legend th.jm-num.is-sorted:not(:first-child)';

        static::assertSame([['padding-left', '24px']], self::declarationsOf($selector, null), 'its arrow stands left of its label, where the columns of this table leave 12px');
        $all = self::selectorsIn(self::rules(), null);
        static::assertGreaterThan(array_search('.jm-table.jm-table--legend :is(th, td).jm-num:not(:first-child)', $all, true), array_search($selector, $all, true));
        foreach (self::rules() as $rule) {
            if (\in_array($selector, $rule['selectors'], true)) {
                static::assertNull($rule['at']);
                static::assertSame([$selector], $rule['selectors']);
            }
        }
        static::assertSame([['right', '100%'], ['left', 'auto'], ['margin-right', '4px'], ['margin-left', '0']], self::declarationsOf('.jm-num .jm-sort__icon', null));
    }

    public function testATagThatIsALinkKeepsItsColours(): void
    {
        static::assertSame(self::declarationsOf('.jm-tag--warn', null), self::declarationsOf('.jm a.jm-tag--warn', null));
        static::assertSame(self::declarationsOf('.jm-tag--bad', null), self::declarationsOf('.jm a.jm-tag--bad', null));
        static::assertContains(['color', 'var(--jm-warn)'], self::declarationsOf('.jm a.jm-tag--warn', null));
        static::assertContains(['color', 'var(--jm-bad)'], self::declarationsOf('.jm a.jm-tag--bad', null));
        static::assertSame([['text-decoration', 'none']], self::declarationsOf('.jm a.jm-tag', null));
        static::assertSame([['text-decoration', 'underline']], self::declarationsOf('.jm a.jm-tag:hover', null));
    }

    public function testTheLegendInAHeaderStaysOnOneLineInTheLettersOfTheHeader(): void
    {
        static::assertSame([['flex-wrap', 'nowrap'], ['gap', '12px'], ['margin', '0'], ['color', 'inherit'], ['font-size', 'inherit']], self::declarationsOf('.jm-table .jm-legend', null));
    }

    public function testTheHiddenNameOfAHeaderStaysInsideTheScrollingBoxOfItsTable(): void
    {
        static::assertContains(['position', 'absolute'], self::declarationsOf('.jm-visually-hidden', null));
        static::assertSame([['position', 'relative'], ['display', 'block']], self::declarationsOf('.jm-legend-heading', null), 'the name of a legend header is placed against its heading, not against the page');
        static::assertContains(['position', 'relative'], self::declarationsOf('.jm-sort', null), 'the name of a sortable legend header is placed against its link');
    }

    public function testTheTableATileLeadsToStopsUnderTheStickyHeaderAtEachStep(): void
    {
        $steps = [];
        foreach (self::rules() as $rule) {
            if (\in_array('body.jm .jm-part', $rule['selectors'], true)) {
                foreach ($rule['declarations'] as [$property, $value]) {
                    if ($property === 'scroll-margin-top') {
                        $steps[$rule['at'] ?? ''] = $value;
                    }
                }
            }
        }

        static::assertCount(2, $steps);
        foreach ($steps as $at => $margin) {
            static::assertSame([['scroll-margin-top', $margin]], self::declarationsOf('body.jm .jm-table-wrap', $at === '' ? null : $at), $at);
            static::assertSame([['scroll-margin-top', $margin]], self::declarationsOf('body.jm .jm-panel', $at === '' ? null : $at), $at);
        }

        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if ((str_contains($selector, '.jm-table-wrap') || str_contains($selector, '.jm-panel')) && \in_array('scroll-margin-top', array_column($rule['declarations'], 0), true)) {
                    static::assertStringStartsWith('body.jm ', $selector, 'without the sticky header of the standalone page, nothing holds the table back');
                }
            }
        }
    }

    public function testATableWithTheLegendInItsHeaderSparesItsRoomToFitTheBoxOfEasyAdmin(): void
    {
        static::assertSame([['padding-right', '6px'], ['padding-left', '6px']], self::declarationsOf('.jm-table.jm-table--legend :is(th, td).jm-num:not(:first-child)', null));
        static::assertSame([['min-width', '220px']], self::declarationsOf('.jm-table.jm-table--legend .jm-col-route', null));
        static::assertSame([['width', '74px']], self::declarationsOf('.jm-table--legend .jm-bar svg', null));
        static::assertSame([['white-space', 'normal']], self::declarationsOf('.jm-table.jm-table--legend tbody td.jm-col-problems', null), 'the tags of a route wrap rather than widen the table');
        static::assertContains(['white-space', 'nowrap'], self::declarationsOf('.jm-tag', null), 'a tag never breaks inside itself');
        static::assertSame([['padding-left', '10px']], self::declarationsOf('.jm-table:has(.jm-split) :is(th, td):not(:first-child)', null), 'the tables of Background keep their room');
        static::assertContains(['width', '94px'], self::declarationsOf('.jm-bar svg', null));
    }

    public function testTheValueOfABarWidensItsColumnRatherThanOverflowIntoTheNextOne(): void
    {
        static::assertContains(['display', 'flex'], self::declarationsOf('.jm-bar', null), 'the bars of a column start on one line');
        static::assertContains(['flex', 'none'], self::declarationsOf('.jm-bar svg', null), 'a long value leaves the bar its length');
        static::assertSame([['width', '1px']], self::declarationsOf('.jm-table td:has(> .jm-bar)', null), 'the room a table has to spare goes to its other columns, not between a bar and its value');
        static::assertContains(['min-width', '58px'], self::declarationsOf('.jm-bar__value', null));
        static::assertNotContains('width', array_column(self::declarationsOf('.jm-bar__value', null), 0));
    }

    public function testTheTableWithTheLegendKeepsItsWidthWithoutHas(): void
    {
        $has = [];
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, ':has(')) {
                    $has[] = $selector;
                }
            }
        }

        static::assertNotEmpty($has);
        foreach ($has as $selector) {
            static::assertDoesNotMatchRegularExpression('/jm-legend|jm-table--legend|jm-table-wrap/', $selector, 'a browser without :has() would let the table grow');
        }
    }

    public function testTheLineOfTheNodeStaysHiddenWhateverTheHostSaysOfAParagraph(): void
    {
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-node[hidden]', null));
        static::assertSame([['color', 'var(--jm-warn)']], self::declarationsOf('.jm-node__changed', null));

        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                static::assertStringNotContainsString('data-jm-node-changed', $selector);
                if (str_contains($selector, 'jm-node') && $selector !== '.jm-node[hidden]') {
                    static::assertSame([], array_values(array_filter($rule['declarations'], static fn(array $declaration): bool => \in_array($declaration[0], ['display', 'visibility', 'content-visibility'], true))), $selector . ' would show the line again');
                }
            }
        }

        $all = self::selectorsIn(self::rules(), null);
        static::assertGreaterThan(array_search('.jm-node', $all, true), array_search('.jm-node[hidden]', $all, true));
        static::assertStringContainsString('<p class="jm-node" data-jm-node="{{ head.node }}" data-jm-node-changed hidden>', (string) file_get_contents(__DIR__ . '/../../templates/dashboard/_modal.html.twig'));
    }

    public function testTheUnknownToneHasAFrameOfItsOwnAndAWordReadableOnItsTagInBothThemes(): void
    {
        static::assertSame([['border-color', 'var(--jm-unknown-border)'], ['background', 'var(--jm-surface-strong)'], ['color', 'var(--jm-unknown)']], self::declarationsOf('.jm-tag--unknown', null));

        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $card = self::over(self::colour($theme['--jm-surface'] ?? ''), self::colour($theme['--jm-bg'] ?? ''));
            $tag = self::over(self::colour($theme['--jm-surface-strong'] ?? ''), $card);
            $text = self::colour($theme['--jm-unknown'] ?? '');

            static::assertGreaterThanOrEqual(4.5, self::contrast($text, $tag), implode(', ', $selectors));
            static::assertGreaterThan(self::colour($theme['--jm-border'] ?? '')[3], self::colour($theme['--jm-unknown-border'] ?? '')[3], 'its frame stands out from a plain one');
        }
    }

    /**
     * @return iterable<string, array{string, string, list<string>, list<string>}>
     */
    public static function blocksOfADetail(): iterable
    {
        yield 'head' => ['component_head', '/jm-chead(?:__[a-z]+)?(?:--[a-z]+)?/', ['jm-chead', 'jm-chead--bare', 'jm-chead__line', 'jm-chead__name', 'jm-chead__note', 'jm-chead__reading', 'jm-chead__version'], []];
        yield 'checks' => ['component_checks', '/jm-cchecks?(?:__[a-z]+)?(?:--[a-z]+)?/', ['jm-ccheck', 'jm-ccheck__age', 'jm-ccheck__body', 'jm-ccheck__cause', 'jm-ccheck__head', 'jm-ccheck__id', 'jm-ccheck__text', 'jm-ccheck__title', 'jm-cchecks'], ['jm-ccheck--bad', 'jm-ccheck--warn']];
        yield 'boxes' => [
            'figure_boxes',
            '/jm-fbox(?:es)?(?:__[a-z]+)?(?:--[a-z]+)?/',
            ['jm-fbox', 'jm-fbox__reading', 'jm-fboxes', 'jm-fboxes__row'],
            [],
        ];
    }

    /**
     * @param list<string> $written the classes the template writes whole
     * @param list<string> $toned   the classes it makes of a tone
     */
    #[DataProvider('blocksOfADetail')]
    public function testEveryClassOfABlockOfADetailHasARuleAndEveryRuleAClassOfItsTemplate(string $block, string $pattern, array $written, array $toned): void
    {
        $template = (string) file_get_contents(__DIR__ . '/../../templates/dashboard/block/' . $block . '.html.twig');
        preg_match_all($pattern, $template, $used);
        $used = array_values(array_unique($used[0]));
        sort($used);

        $styled = [];
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (preg_match_all($pattern, $selector, $classes) > 0) {
                    static::assertContains($rule['at'], [null, '@media (forced-colors: active)'], $selector);
                    static::assertStringNotContainsString(':has(', $selector, 'a browser without :has() would let the page grow');
                    static::assertNotSame([], $rule['declarations'], $selector);
                    array_push($styled, ...$classes[0]);
                }
            }
        }
        $styled = array_values(array_unique($styled));
        sort($styled);
        $expected = [...$written, ...$toned];
        sort($expected);

        static::assertSame($written, $used);
        static::assertSame($expected, $styled);
        foreach ($toned as $class) {
            static::assertStringContainsString(substr($class, 0, (int) strrpos($class, '--') + 2) . "' ~", $template, $class);
        }

        preg_match_all('/class="([^"{]*)/', $template, $classes);
        $all = implode("\n", self::selectorsIn(self::rules(), null));
        foreach (array_unique(preg_split('/\s+/', implode(' ', $classes[1]), -1, \PREG_SPLIT_NO_EMPTY) ?: []) as $class) {
            foreach (str_ends_with($class, '--') ? [$class . 'bad', $class . 'warn', $class . 'info'] : [$class] as $whole) {
                static::assertMatchesRegularExpression('/\.' . preg_quote($whole, '/') . '(?![a-z0-9_-])/', $all, $whole . ' is written by the template and has no rule');
            }
        }
        static::assertStringNotContainsString(' style=', $template);
    }

    public function testNoRuleIsLeftForTheCardTheGaugesAndTheFactsOfTheOldDetail(): void
    {
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                static::assertDoesNotMatchRegularExpression('/\.jm-(?:components?|vitals?|gauges?|facts?)(?![a-z0-9])|\.jm-panel__note(?![a-z0-9_-])/', $selector);
            }
        }

        foreach (['components', 'gauges', 'facts'] as $block) {
            static::assertFileDoesNotExist(__DIR__ . '/../../templates/dashboard/block/' . $block . '.html.twig');
        }
    }

    public function testTheHeadOfAComponentWrapsOnOneLineAndBreaksALongNameOrVersion(): void
    {
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['gap', '16px'], ['margin-bottom', '16px']], self::declarationsOf('.jm-chead', null));
        static::assertSame([['margin-bottom', '0']], self::declarationsOf('.jm-chead--bare', null), 'a head with nothing to show takes no room');
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['align-items', 'baseline'], ['gap', '2px 12px']], self::declarationsOf('.jm-chead__line', null));
        static::assertSame(
            [['min-width', '0'], ['color', 'var(--jm-text-strong)'], ['font-size', '22px'], ['font-weight', '700'], ['letter-spacing', '-.01em'], ['overflow-wrap', 'anywhere']],
            self::declarationsOf('.jm .jm-chead__name', null),
        );
        static::assertSame(array_column(self::declarationsOf('.jm-heading__title', null), 1, 0), array_intersect_key(array_column(self::declarationsOf('.jm .jm-chead__name', null), 1, 0), ['color' => 1, 'font-size' => 1, 'font-weight' => 1, 'letter-spacing' => 1]), 'the name of a component titles its page like the name of a screen');
        static::assertSame([], self::declarationsOf('.jm-chead__name', null), 'it sits on a heading: its rules go through .jm');
        static::assertSame([['min-width', '0'], ['color', 'var(--jm-muted)'], ['overflow-wrap', 'anywhere'], ['font-size', '14px']], self::declarationsOf('.jm-chead__version', null));
        static::assertSame([['min-width', '0'], ['color', 'var(--jm-muted)'], ['overflow-wrap', 'anywhere'], ['font-size', '13px']], self::declarationsOf('.jm-chead__note', null));
        static::assertSame([['color', 'var(--jm-muted)'], ['font-size', '14px']], self::declarationsOf('.jm .jm-chead__reading', null));
        static::assertSame([], self::declarationsOf('.jm-chead__reading', null), 'it sits on a paragraph: its rules go through .jm');
    }

    public function testTheChecksOfAComponentAreOneCardWithALinePerCheck(): void
    {
        static::assertSame([['margin-bottom', '20px']], self::declarationsOf('.jm-cchecks', null));
        static::assertSame([['display', 'grid'], ['grid-template-columns', '14px minmax(0, 1fr)'], ['column-gap', '12px'], ['padding', '5px 0']], self::declarationsOf('.jm .jm-ccheck', null), 'the dot keeps its column, as on the cards of the Overview');
        static::assertSame([], self::declarationsOf('.jm-ccheck', null));
        static::assertSame([['grid-area', '1 / 2'], ['display', 'flex'], ['flex-direction', 'column'], ['gap', '2px'], ['min-width', '0']], self::declarationsOf('.jm-ccheck__body', null));
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['align-items', 'baseline'], ['gap', '2px 10px'], ['font-size', '14px'], ['line-height', '20px']], self::declarationsOf('.jm .jm-ccheck__head', null));
        static::assertSame([['flex', '1 1 auto'], ['min-width', '0'], ['color', 'var(--jm-text)'], ['font-weight', '400'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-ccheck__title', null));
        static::assertSame([['color', 'var(--jm-warn)']], self::declarationsOf('.jm-ccheck--warn .jm-ccheck__title', null), 'its headline takes the colour of its tone');
        static::assertSame([['color', 'var(--jm-bad-strong)']], self::declarationsOf('.jm-ccheck--bad .jm-ccheck__title', null));
    }

    public function testTheIdTheCauseAndTheExplanationOfACheckBreakAnywhereAndTheCauseIsInFixedWidth(): void
    {
        static::assertSame([['min-width', '0'], ['color', 'var(--jm-muted)'], ['font-size', '12px'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm .jm-ccheck__id', null));
        static::assertSame([], self::declarationsOf('.jm-ccheck__id', null), 'it sits on a code: the size of .jm code would win');
        static::assertContains(['font-family', 'var(--jm-font-mono)'], self::declarationsOf('.jm code', null));
        static::assertSame([['min-width', '0'], ['color', 'var(--jm-muted)'], ['font-size', '12px'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-ccheck__age', null));
        static::assertSame([['font-family', 'var(--jm-font-mono)'], ['font-size', '12.5px'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm .jm-ccheck__cause', null));
        static::assertSame([['color', 'var(--jm-muted)'], ['font-size', '13px'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm .jm-ccheck__text', null));

        foreach (['.jm .jm-ccheck__id', '.jm-ccheck__age', '.jm .jm-ccheck__cause', '.jm .jm-ccheck__text', '.jm-ccheck__title'] as $selector) {
            static::assertContains(['overflow-wrap', 'anywhere'], self::declarationsOf($selector, null), $selector . ' holds text of a check that may have no space where the card ends');
        }
        static::assertContains(['min-width', '0'], self::declarationsOf('.jm-ccheck__body', null), 'the column of the texts gives way before the card grows');
    }

    public function testTheAgeOfATableSitsBesideItsTitle(): void
    {
        static::assertSame([['flex', 'none']], self::declarationsOf('.jm .jm-panel__age', null));
        static::assertSame([], self::declarationsOf('.jm-panel__age', null), 'a rule of the tag it also is must not win over its own');
        static::assertNotContains('justify-content', array_column(self::declarationsOf('.jm-card__head', null), 0), 'the age follows the title');
        static::assertStringContainsString('class="jm-tag jm-panel__age{{', (string) file_get_contents(__DIR__ . '/../../templates/dashboard/block/table.html.twig'));
    }

    public function testTheWordOfABoxBeingReadIsMuted(): void
    {
        static::assertSame(
            [['display', 'flex'], ['flex', '1 0 auto'], ['align-items', 'center'], ['min-height', '71.5px'], ['color', 'var(--jm-muted)'], ['font-size', '14px']],
            self::declarationsOf('.jm .jm-fbox__reading', null),
        );
        static::assertContains(['background', 'var(--jm-flat-bg)'], self::declarationsOf('.jm .jm-fbox', null), 'a box being read is flat as the card that takes its place');
        static::assertContains(['border-color', 'transparent'], self::declarationsOf('.jm .jm-fbox', null));
        static::assertSame([], self::declarationsOf('.jm-fbox__reading', null), 'it sits on a paragraph: its rules go through .jm');
    }

    public function testTheInfoToneOfATagHasAWordReadableInBothThemes(): void
    {
        static::assertSame([['border-color', 'var(--jm-info-border)'], ['background', 'var(--jm-info-bg)'], ['color', 'var(--jm-primary-light)']], self::declarationsOf('.jm-tag--info', null));

        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $card = self::over(self::colour($theme['--jm-surface'] ?? ''), self::colour($theme['--jm-bg'] ?? ''));
            $tag = self::over(self::colour($theme['--jm-info-bg'] ?? ''), $card);

            static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme['--jm-primary-light'] ?? ''), $tag), implode(', ', $selectors));
            static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme['--jm-muted'] ?? ''), $card), 'a label, a zero and the word Reading… on a box, ' . implode(', ', $selectors));
        }
    }

    public function testTheCardsOfTheScreensFillRowsOfTwoOnceTwoTablesFit(): void
    {
        $gap = 'var(--jm-grid-gap)';
        $two = '@container jm-digests (width >= 892px)';

        static::assertContains(['--jm-grid-gap', '24px'], self::declarationsOf('.jm', null));
        static::assertContains(['--jm-card-gutter', '20px'], self::declarationsOf('.jm', null));
        static::assertContains(['--jm-max-width', '1584px'], self::declarationsOf('.jm', null));
        static::assertSame([['--jm-max-width', 'min(1920px, 100vw)'], ['--jm-wide-turn', '1']], self::declarationsOf('.jm[data-jm-width="wide"]', null));
        static::assertSame([['container-type', 'inline-size'], ['container-name', 'jm-digests'], ['display', 'grid'], ['grid-template-columns', 'repeat(12, minmax(0, 1fr))'], ['gap', $gap], ['margin-bottom', $gap]], self::declarationsOf('.jm-digests', null));
        static::assertContains(['grid-column', 'span 12'], self::declarationsOf('.jm-digest', null), 'one column while two tables do not fit');
        static::assertContains(['min-width', '0'], self::declarationsOf('.jm-digest', null));
        static::assertSame([['grid-column', 'span 6']], self::declarationsOf('.jm-digest', $two));
        foreach (['.jm-digest--alone', '.jm-digest--row'] as $whole) {
            static::assertSame([['grid-column', 'span 12']], self::declarationsOf($whole, $two), $whole . ' has a row of its own');
        }
        foreach (['.jm-digest__scroll', '.jm-digest__none', '.jm-awaited__lines'] as $rows) {
            static::assertContains(['min-height', '248px'], self::declarationsOf($rows, null), 'a card keeps its height, whatever it lists');
        }

        static::assertSame([['max-width', 'none']], self::declarationsOf('.jm-screen--wide', null), 'the page of the cards takes the width of the page');
        static::assertContains(['--jm-grid-gap', 'var(--ea-sp-16)'], array_merge(...array_column(array_filter(self::rules('jmonitor-easyadmin.css'), static fn(array $rule): bool => $rule['selectors'] === ['.jm.jm--easyadmin[data-jm-theme]']), 'declarations')));

        foreach ([...self::rules(), ...self::rules('jmonitor-easyadmin.css')] as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, 'jm-digest') || str_contains($selector, 'jm-screen--wide')) {
                    static::assertStringNotContainsString(':has(', $selector);
                    static::assertFalse($rule['at'] !== null && str_starts_with($rule['at'], '@media (m'), $selector . ' is laid out by the room it has, not by the window');
                }
            }
        }
    }

    public function testTheCardsOfTheOverviewAreFlatAndTheirTextIsReadableInBothThemes(): void
    {
        foreach (['.jm-srv', '.jm-pills', '.jm-digest'] as $card) {
            $declarations = self::declarationsOf($card, null);
            static::assertSame([], array_intersect(['border', 'border-color', 'border-radius', 'background'], array_column($declarations, 0)), $card . ' is flat as every card');
        }

        static::assertSame([['color', 'var(--jm-muted)']], self::declarationsOf('.jm .jm-digest__table .jm-digest__cell--zero', null), 'a zero is read on the ground of its row');

        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            foreach (['--jm-flat-bg', '--jm-flat-strong-bg'] as $ground) {
                $ground = self::colour($theme[$ground] ?? '');
                static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme['--jm-muted'] ?? ''), $ground), implode(', ', $selectors));
            }
        }
    }

    public function testTheCurveOfACardTakesARowOfItsOwnWhoseRoomItsFrameKeeps(): void
    {
        $curve = [...array_column(self::declarationsOf('.jm-digest__group .jm-curve', null), 1, 0), ...array_column(self::declarationsOf('.jm-digest__group .jm-sparkline', null), 1, 0)];
        $awaited = array_column(self::declarationsOf('.jm-awaited--curve', null), 1, 0);

        static::assertSame(['1 0 100%', 'none'], [$curve['flex'], $curve['max-width']]);
        foreach (['flex', 'height', 'margin', 'border-radius'] as $property) {
            static::assertSame($curve[$property], $awaited[$property], 'the page does not move when the curves arrive: ' . $property);
        }
    }

    public function testNothingIsZoomed(): void
    {
        static::assertDoesNotMatchRegularExpression('/[\s;{]zoom\s*:/', (string) file_get_contents(__DIR__ . '/../../public/jmonitor.css'), 'a zoom freezes Chromium under EasyAdmin, whose style sheet sets "all: revert-layer" on the content');
    }

    public function testOnceThreeTablesFitTheCurvesShareTheFirstRowAndTheOtherCardsTheNext(): void
    {
        $span = static fn(string $selector): array => self::declarationsOf($selector, '@container jm-digests (width >= 1464px)');
        $parts = '[data-jm-parts]:not([data-jm-parts="1"])';

        static::assertSame([['grid-row', '2 / span 2'], ['grid-column', 'span 12']], $span('.jm-digest'), 'a card that draws no curve stands under the curves');
        static::assertSame([['grid-row', '1'], ['grid-column', 'span 12']], $span('.jm .jm-digests > .jm-digest--curve'));
        foreach (['2' => 'span 6', '3' => 'span 4'] as $curves => $columns) {
            static::assertSame([['grid-column', $columns]], $span('.jm [data-jm-curves="' . $curves . '"] > .jm-digest--curve'));
        }
        static::assertSame([['grid-column', 'span 6']], $span('.jm [data-jm-far="2"] > .jm-digest'));
        static::assertSame([['grid-column', 'span 4']], $span('.jm [data-jm-far="3"] > .jm-digest'));
        static::assertSame([['grid-column', 'span 3']], $span('.jm [data-jm-far="4"] > .jm-digest'));
        foreach (['2' => 'span 12', '3' => 'span 8', '4' => 'span 6'] as $columns => $two) {
            static::assertSame([['grid-column', $two]], $span('.jm [data-jm-far="' . $columns . '"] > ' . $parts), 'the cards of several sections have two columns');
        }
        static::assertSame([[['grid-row', '2']], [['grid-row', '3']]], [$span('.jm [data-jm-short] > [data-jm-face="gauges"]'), $span('.jm [data-jm-short] > [data-jm-face="tiles"]')], 'two short cards share a column, and one alone keeps the height of the row');
        static::assertSame([], array_filter(self::rules(), static fn(array $rule): bool => array_intersect(['order'], array_column($rule['declarations'], 0)) !== [] && preg_grep('/\.jm-digest(?:__part)?(?![\w-])[^ ]*$/', $rule['selectors']) !== []), 'the cards are read in the order they are shown');
    }

    public function testTheCardsOfTheSectionsStandSideBySideWhereTheyHaveRoom(): void
    {
        $row = '@container jm-row (width >= 600px)';
        $pair = '.jm-digest__parts:not(.jm-digest__parts--two) > [data-jm-face="lines"]';

        static::assertSame([['container-type', 'inline-size'], ['container-name', 'jm-row'], ['padding', '0']], self::declarationsOf('.jm-digest--row', null), 'the row is no card: its sections are');
        static::assertContains(['grid-template-columns', 'minmax(0, 1fr)'], self::declarationsOf('.jm-digest__parts', null));
        static::assertContains(['grid-template-columns', 'repeat(2, minmax(0, 1fr))'], self::declarationsOf('.jm-digest__parts', $row));
        static::assertSame([['grid-template-columns', 'minmax(0, 1fr)']], self::declarationsOf('.jm [data-jm-parts="1"] > .jm-digest__parts', $row));
        static::assertSame([['grid-row', '1 / -1']], self::declarationsOf('.jm-digest__part', $row));
        static::assertSame([['grid-row', 'auto']], self::declarationsOf($pair, $row), 'beside the tasks, the messages and the commands share a column');
        static::assertContains(['display', 'none'], self::declarationsOf($pair . ' .jm-face__item:nth-child(n + 4)', null), 'three lines, then two');
        static::assertContains(['display', 'none'], self::declarationsOf($pair . ' ~ [data-jm-face="lines"] .jm-face__item:nth-child(n + 3)', null));
    }

    public function testInTvModeTheCardsFillTheHeightOfTheScreen(): void
    {
        $tv = self::declarationsOf('.jm-tv .jm-digests', null);

        static::assertContains(['grid-template-rows', 'minmax(0, 1fr)'], $tv, 'the curves take the room left');
        static::assertContains(['grid-auto-rows', '172px'], $tv);
        static::assertContains(['flex', '1 1 0'], self::declarationsOf('.jm-tv .jm-digest__parts', null));
        static::assertContains(['min-height', '0'], self::declarationsOf('.jm .jm-tv [data-jm-face] > .jm-face', null), 'a face takes the height of its card there');
    }

    public function testTheBlueDotsAreDrawnByTheirBorderWhichForcedColorsKeep(): void
    {
        foreach (['.jm-version__dot', '.jm-pill__info'] as $dot) {
            static::assertContains(['border', '4px solid var(--jm-gauge-info, var(--jm-primary))'], self::declarationsOf($dot, null), $dot);
        }
    }

    public function testTheButtonOfTheWidthHasNoGroundAndItsMarkShowsInForcedColors(): void
    {
        static::assertContains(['background', 'none'], self::declarationsOf('.jm .jm-wide__toggle', null));
        static::assertSame([['color', 'var(--jm-text-strong)']], self::declarationsOf('.jm .jm-wide__toggle:is(:hover, :focus-visible)', null));
        foreach (['::before', '::after'] as $bar) {
            static::assertSame([['background', 'ButtonText']], self::declarationsOf('.jm-wide__marker' . $bar, '@media (forced-colors: active)'));
        }
    }

    public function testInTvModeACardThatDrawsACurveShowsThreeRowsAndNoFigureElsewhere(): void
    {
        static::assertContains(['display', 'none'], self::declarationsOf('.jm-tv .jm-digest:not(.jm-digest--curve) > .jm-digest__figures', null));
        foreach (['.jm-tv .jm-digest--curve .jm-digest__table tbody tr:nth-child(n + 4)', '.jm-tv .jm-digest--curve .jm-awaited__line:nth-child(n + 5)'] as $beyond) {
            static::assertContains(['display', 'none'], self::declarationsOf($beyond, null), 'under a curve, three rows');
        }
        static::assertContains(['text-overflow', 'ellipsis'], self::declarationsOf('.jm-face__pool', null), 'the name under a gauge is a flex box, which cuts no text itself');
    }

    public function testACardShowsItsFaceInPlaceOfItsTableUnlessTheBrowserChoseTheTable(): void
    {
        static::assertContains(['display', 'flex'], self::declarationsOf('.jm-face', null));
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-digest[data-jm-face] > .jm-digest__scroll', null));
        static::assertSame([['display', 'none']], self::declarationsOf('.jm [data-jm-users="table"] [data-jm-face="avatars"] > .jm-face', null));
        static::assertSame([['display', 'block']], self::declarationsOf('.jm [data-jm-users="table"] [data-jm-face="avatars"] > .jm-digest__scroll', null));
        foreach (['avatars', 'gauges', 'tiles', 'next', 'lines'] as $kind) {
            $height = self::declarationsOf('.jm [data-jm-face="' . $kind . '"] > .jm-face', null);
            static::assertSame(['min-height'], array_column($height, 0));
            static::assertSame([['height', $height[0][1]]], self::declarationsOf('.jm [data-jm-face="' . $kind . '"] > .jm-awaited__lines', null), 'the page does not move when the ' . $kind . ' arrive');
            static::assertSame($height, self::declarationsOf('.jm [data-jm-face="' . $kind . '"] > .jm-digest__none', null));
        }
    }

    public function testTheFaceOfTheAvatarsLeavesRoomAboveItsFirstRowForWhatLeavesAnAvatar(): void
    {
        static::assertContains(['overflow', 'hidden'], self::declarationsOf('.jm-face', null));
        static::assertContains('padding-top', array_column(self::declarationsOf('.jm .jm-face--avatars .jm-face__items', null), 0), 'the ring and the badge of a first row would be cut');
    }

    public function testTheBadgeOfAnAvatarIsCutOutAlongTheShapeOfItsDot(): void
    {
        $badge = array_column(self::declarationsOf('.jm-face__badge', null), 0);
        static::assertNotContains('background', $badge, 'no round ground under a triangle');
        static::assertNotContains('border-radius', $badge);

        $outline = self::declarationsOf('.jm-face__badge svg', null);
        static::assertContains(['stroke', 'var(--jm-flat-bg)'], $outline, 'the colour of the card, around the shape');
        static::assertContains(['paint-order', 'stroke'], $outline, 'under the dot, which keeps its size');
        static::assertContains(['overflow', 'visible'], $outline);
        static::assertSame([['stroke', 'Canvas']], self::declarationsOf('.jm-face__badge svg', '@media (forced-colors: active)'));
    }

    public function testEveryClassOfAFaceHasARuleAndEveryRuleAClassOfItsTemplate(): void
    {
        $pattern = '/jm-face(?:__[a-z]+)?(?:--[a-z]+)?/';
        $templates = implode(' ', array_map(static fn(string $name): string => (string) file_get_contents(__DIR__ . '/../../templates/dashboard/' . $name), ['_face.html.twig', '_digest.html.twig', 'block/awaited_digests.html.twig']));
        preg_match_all('/class="([^"]*)"/', $templates, $attributes);
        preg_match_all($pattern, implode(' ', $attributes[1]), $used);
        $used = array_values(array_unique($used[0]));

        $styled = [];
        foreach ([...self::rules(), ...self::rules('jmonitor-easyadmin.css')] as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (preg_match_all($pattern, $selector, $classes) > 0) {
                    static::assertContains($rule['at'], [null, '@media (forced-colors: active)', '@container jm-digests (width >= 1464px)', '@container jm-row (width >= 600px)', '@container jm-face (width < 300px)', '@container jm-face (width < 380px)', '@container jm-face (width >= 500px)'], $selector . ' is laid out by the room it has, not by the window');
                    static::assertStringNotContainsString(':has(', $selector);
                    array_push($styled, ...$classes[0]);
                }
            }
        }
        $styled = array_values(array_unique($styled));
        sort($styled);

        $toned = ['jm-face--avatars', 'jm-face--gauges', 'jm-face--tiles', 'jm-face--next', 'jm-face--lines', 'jm-face__item--warn', 'jm-face__item--bad', 'jm-face__value--warn', 'jm-face__value--bad', 'jm-face__value--zero', 'jm-face__name--muted', 'jm-face__lead--warn', 'jm-face__lead--bad'];
        $expected = array_values(array_unique([...array_filter($used, static fn(string $class): bool => !str_ends_with($class, '--')), ...$toned]));
        sort($expected);

        static::assertSame($expected, $styled);
        static::assertStringContainsString('jm-face jm-face--{{ face.kind }}', $templates);
        static::assertStringNotContainsString(' style=', $templates);
    }

    public function testEveryClassOfTheStackHasARuleAndEveryRuleAClassOfItsTemplate(): void
    {
        $pattern = '/jm-(?:stack|srv|pills|pill)(?:__[a-z]+)?(?:--[a-z]+)?/';
        $template = (string) file_get_contents(__DIR__ . '/../../templates/dashboard/block/stack.html.twig');
        preg_match_all('/class="([^"]*)"/', $template, $attributes);
        preg_match_all($pattern, implode(' ', $attributes[1]), $used);
        $used = array_values(array_unique($used[0]));
        sort($used);

        $styled = [];
        foreach ([...self::rules(), ...self::rules('jmonitor-easyadmin.css')] as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (preg_match_all($pattern, $selector, $classes) > 0) {
                    static::assertContains($rule['at'], [null, '@media (forced-colors: active)', '@container jm-stack (width < 820px)'], $selector . ' is laid out by the room it has, not by the window');
                    static::assertStringNotContainsString(':has(', $selector);
                    array_push($styled, ...$classes[0]);
                }
            }
        }
        $styled = array_values(array_unique($styled));
        sort($styled);

        $toned = ['jm-pill--bad', 'jm-pill--warn', 'jm-pill__dot', 'jm-pills__item--bad', 'jm-pills__item--ok', 'jm-pills__item--warn', 'jm-srv__raised--bad', 'jm-srv__raised--warn'];
        $expected = array_values(array_unique([...$used, ...$toned]));
        sort($expected);

        static::assertSame($expected, $styled);
        static::assertStringContainsString('jm-pill jm-pill--{{ pill.tone }}', $template);
        static::assertStringContainsString("{tone: gauge.tone, percent: gauge.percent}", $template);
        static::assertStringContainsString("class: 'jm-pill__dot'", $template);
        static::assertStringNotContainsString(' style=', $template);
        static::assertSame([['container-type', 'inline-size'], ['container-name', 'jm-stack']], \array_slice(self::declarationsOf('.jm-stack', null), 0, 2));
        static::assertSame([['flex-basis', '100%']], self::declarationsOf('.jm-stack > .jm-card', '@container jm-stack (width < 820px)'), 'one column where two cards do not fit in a row');
    }

    public function testTheHeadOfACardOfAScreenIsOneRowWithAButtonAsLargeAsAFinger(): void
    {
        static::assertSame([['container-type', 'inline-size'], ['container-name', 'jm-head'], ['flex-wrap', 'nowrap'], ['gap', '8px'], ['min-height', '48px'], ['margin-bottom', '8px'], ['padding', '0 calc(var(--jm-card-gutter) - 14px) 0 var(--jm-card-gutter)']], self::declarationsOf('.jm .jm-digest__head', null), 'written under .jm, or the head of a card wins');
        $says = array_column(self::declarationsOf('.jm-digest__says', null), 1, 0);
        static::assertSame(['wrap', '44px', 'hidden'], [$says['flex-wrap'], $says['height'], $says['overflow']], 'what has no room beside the name goes to a line that is not shown');
        static::assertSame([['min-height', '44px']], self::declarationsOf('.jm-digest__says > *', null));
        static::assertSame([['flex', 'none']], \array_slice(self::declarationsOf('.jm .jm-digest__head .jm-card__title', null), 0, 1), 'its name is never cut');
        static::assertContains(['flex', '0 1 auto'], self::declarationsOf('.jm-digest__top', null), 'the words of its top are, where they have no room');
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-digest__noun', '@container jm-head (width < 440px)'));
        foreach (['.jm .jm-digest__head .jm-card__title', '.jm .jm-pills__head .jm-card__title'] as $title) {
            static::assertContains(['font-size', '19px'], self::declarationsOf($title, null), $title);
        }
        $open = array_column(self::declarationsOf('.jm .jm-digest__open', null), 1, 0);
        static::assertSame(['44px', '44px', 'none', 'auto', 'var(--jm-muted)'], [$open['width'], $open['height'], $open['flex'], $open['margin-left'], $open['color']]);
        static::assertSame([['display', 'flex'], ['flex', 'none'], ['color', 'var(--jm-muted)'], ['opacity', '.7']], self::declarationsOf('.jm-card__icon', null));
    }

    public function testTheFiguresOfACardStandOnOneLineEachBeforeItsLabel(): void
    {
        static::assertSame([['padding', '0 var(--jm-card-gutter)'], ['overflow', 'hidden']], self::declarationsOf('.jm-digest__figures', null));
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['gap', '4px 8px']], self::declarationsOf('.jm-digest__groups', null));
        $group = array_column(self::declarationsOf('.jm-digest__group', null), 1, 0);
        static::assertSame('wrap', $group['flex-wrap']);
        static::assertArrayNotHasKey('border-left', $group);
        static::assertSame([['flex-direction', 'row-reverse'], ['align-items', 'baseline'], ['gap', '6px'], ['min-height', '28px']], self::declarationsOf('.jm-digest__group > .jm-digest__figure', null));
        static::assertSame([['padding-right', '14px']], self::declarationsOf('.jm-digest__group:not(:last-child)', null));
    }

    public function testAFigureOfACardTellsItsToneAndItsZeroInTheColoursOfTheTiles(): void
    {
        static::assertContains(['font-size', '22px'], self::declarationsOf('.jm .jm-digest__value', null));
        static::assertSame([['color', 'var(--jm-muted)']], self::declarationsOf('.jm .jm-digest__value--zero', null));
        static::assertSame([['color', 'var(--jm-warn)']], self::declarationsOf('.jm .jm-digest__value--warn', null));
        static::assertSame([['color', 'var(--jm-bad)']], self::declarationsOf('.jm .jm-digest__value--bad', null));
    }

    public function testACardCutsItsNames(): void
    {
        $name = array_column(self::declarationsOf('.jm-digest__name', null), 1, 0);
        static::assertSame(['1 1 0', '0', 'hidden', 'ellipsis', 'nowrap'], [$name['flex'], $name['min-width'], $name['overflow'], $name['text-overflow'], $name['white-space']]);
    }

    public function testTheTableOfACardCutsItsNamesAndScrollsOnceTheyHaveNoRoomLeft(): void
    {
        static::assertContains(['overflow-x', 'auto'], self::declarationsOf('.jm-digest__scroll', null));
        static::assertSame([['background', 'var(--jm-flat-strong-bg)']], self::declarationsOf('.jm .jm-digest__table tbody tr > *', null), 'the ground of a row leads the eye from a name to its figures');
        static::assertNotSame([], self::declarationsOf('.jm .jm-digest__table tbody tr > *', '@media (forced-colors: active)'), 'a row is not told by its ground alone');
        $name = array_column(self::declarationsOf('.jm .jm-digest__table > * > tr > :first-child', null), 1, 0);
        static::assertSame(['100%', '140px', '0', 'left'], [$name['width'], $name['min-width'], $name['max-width'], $name['text-align']]);
        $cell = array_column(self::declarationsOf('.jm .jm-digest__table td', null), 1, 0);
        static::assertSame(['right', 'nowrap', 'tabular-nums'], [$cell['text-align'], $cell['white-space'], $cell['font-variant-numeric']]);
        $namespace = array_column(self::declarationsOf('.jm-digest__namespace', null), 1, 0);
        static::assertSame(['0 1 auto', 'hidden', 'ellipsis'], [$namespace['flex'], $namespace['overflow'], $namespace['text-overflow']]);
        static::assertSame([['flex', '0 0 auto'], ['max-width', '100%']], self::declarationsOf('.jm-digest__cell .jm-digest__name', null), 'the name of a class keeps its room, its namespace gives up its own');
        static::assertSame([['color', 'var(--jm-text-strong)']], self::declarationsOf('.jm .jm-digest__table thead .is-sorted', null));
        static::assertContains(['opacity', '0'], self::declarationsOf('.jm-digest__arrow', null));
        foreach (['.jm .is-sorted .jm-digest__arrow', '.jm-digest__sort:hover .jm-digest__arrow', '.jm-digest__sort:focus-visible .jm-digest__arrow'] as $arrow) {
            static::assertSame([['opacity', '1']], self::declarationsOf($arrow, null), $arrow);
        }
        static::assertNotSame([], self::declarationsOf('.jm .jm-digest__table thead .is-sorted', '@media (forced-colors: active)'), 'the sorted column is not told by its colour alone');
        static::assertSame([['visibility', 'hidden']], self::declarationsOf('.jm-digest__arrow', '@media (scripting: none)'), 'nothing says a header sorts where it cannot');
    }

    public function testACardIsFlatItsHeadIncludedAndKeepsABorderForForcedColours(): void
    {
        static::assertSame([['min-width', '0'], ['border', '1px solid transparent'], ['border-radius', 'var(--jm-radius)'], ['background', 'var(--jm-flat-bg)'], ['overflow', 'clip']], self::declarationsOf('.jm-card', null));
        static::assertSame(
            [['display', 'flex'], ['flex-wrap', 'wrap'], ['align-items', 'center'], ['gap', '0 8px'], ['padding', '14px var(--jm-card-gutter) 6px']],
            self::declarationsOf('.jm-card__head', null),
        );
        static::assertSame(
            [['min-width', '0'], ['margin', '0'], ['color', 'var(--jm-text-strong)'], ['font-size', '16px'], ['font-weight', '500'], ['line-height', '24px'], ['overflow-wrap', 'anywhere']],
            self::declarationsOf('.jm .jm-card__title', null),
        );
        static::assertSame([], self::declarationsOf('.jm-card__title', null), 'it sits on a heading: its rules go through .jm');
        static::assertSame(
            [['min-width', '0'], ['margin-left', 'auto'], ['color', 'var(--jm-muted)'], ['font-size', '12px'], ['line-height', '20px'], ['overflow-wrap', 'anywhere']],
            self::declarationsOf('.jm .jm-card__mention', null),
        );
        static::assertSame([], self::declarationsOf('.jm-card__mention', null), 'it may sit on a code: the size of .jm code would win');
        static::assertContains(['font-family', 'var(--jm-font-mono)'], self::declarationsOf('.jm code', null));
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['gap', '8px'], ['padding', '6px var(--jm-card-gutter) 16px']], self::declarationsOf('.jm-card__body', null));
        static::assertSame([['margin', '0']], self::declarationsOf('.jm-card__body > .jm-notice', null));
        static::assertSame([['margin', '0'], ['padding', '0'], ['list-style', 'none']], self::declarationsOf('.jm .jm-card__list', null));
        static::assertSame([['margin', '0'], ['color', 'var(--jm-muted)'], ['font-size', '13px'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm .jm-card__more', null));
        static::assertSame([], self::declarationsOf('.jm-card__more', null), 'it sits on a paragraph: its rules go through .jm');
    }

    public function testEachToneHasTheColourOfItsIcon(): void
    {
        foreach (['ok' => 'var(--jm-ok)', 'warn' => 'var(--jm-warn)', 'bad' => 'var(--jm-bad-strong)', 'unknown' => 'var(--jm-muted)', 'info' => 'var(--jm-muted)', 'off' => 'var(--jm-muted)'] as $tone => $colour) {
            static::assertSame([['color', $colour]], self::declarationsOf('.jm-card__dot--' . $tone, null), $tone);
        }
        static::assertSame('var(--jm-warn)', self::theme(self::DARK)['--jm-card-dot-warn'] ?? null);
        static::assertSame('var(--jm-bad-strong)', self::theme(self::DARK)['--jm-card-dot-bad'] ?? null);
        static::assertContains(['color', 'CanvasText'], self::declarationsOf('.jm-card__dot', '@media (forced-colors: active)'));
        static::assertContains(['forced-color-adjust', 'none'], self::declarationsOf('.jm-card__dot', '@media (forced-colors: active)'));
    }

    public function testForcedColoursTellTheTabShownAndKeepTheFocusOfTheKeyboard(): void
    {
        static::assertSame([['outline', '1px solid CanvasText']], self::declarationsOf('.jm .jm-dcard__tab[aria-selected="true"]:not(:focus-visible)', '@media (forced-colors: active)'));
    }

    public function testForcedColoursTellTheTabDisplayedAndTheSwitchThatIsOn(): void
    {
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-tabs:empty', null));
        static::assertNotContains('border-bottom', array_column(self::declarationsOf('.jm .jm-tabs__item', null), 0), 'forced colours draw a transparent border under every tab');
        static::assertContains(['border-bottom', '2px solid var(--jm-primary)'], self::declarationsOf('.jm .jm-tabs__item[aria-current="page"]', null));
        static::assertSame([['background', 'ButtonText']], self::declarationsOf('.jm-switch__thumb', '@media (forced-colors: active)'));
        static::assertSame([['border-color', 'Highlight'], ['background', 'Highlight']], self::declarationsOf('.jm-tabmenu__row[aria-checked="true"] > .jm-switch', '@media (forced-colors: active)'));
        static::assertSame([['background', 'HighlightText']], self::declarationsOf('.jm-tabmenu__row[aria-checked="true"] > .jm-switch > .jm-switch__thumb', '@media (forced-colors: active)'));
    }

    public function testForcedColorsDrawEveryDotInTheColourOfTheTextAlsoUnderEasyAdmin(): void
    {
        $forced = '@media (forced-colors: active)';
        $rules = self::rules();
        $last = null;
        foreach ($rules as $index => $rule) {
            if ($rule['at'] === $forced && \in_array('.jm-card__dot', $rule['selectors'], true)) {
                $last = $index;
            }
        }

        static::assertNotNull($last);
        static::assertSame([['forced-color-adjust', 'none'], ['color', 'CanvasText']], $rules[$last]['declarations']);
        foreach ($rules as $index => $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, 'jm-card__dot') && $index !== $last) {
                    static::assertMatchesRegularExpression('/^\.jm-card__dot(?:--[a-z]+)?$/', $selector, 'no rule outweighs the one of the forced colours');
                    static::assertLessThan($last, $index, $selector . ' comes before the forced colours');
                }
            }
        }
        foreach (self::rules('jmonitor-easyadmin.css') as $rule) {
            foreach ($rule['selectors'] as $selector) {
                static::assertStringNotContainsString('jm-card__dot', $selector, 'the sheet of EasyAdmin, read after, would win over the forced colours: it gives its tones through the tokens');
            }
        }
    }

    public function testTheWordsOfACardAreReadableAndItsDotsStandOutInBothThemes(): void
    {
        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $card = self::colour($theme['--jm-flat-bg'] ?? '');
            $row = self::colour($theme['--jm-flat-strong-bg'] ?? '');

            foreach (['--jm-text', '--jm-muted', '--jm-warn', '--jm-bad-strong'] as $name) {
                static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme[$name] ?? ''), $card), $name . ', ' . implode(', ', $selectors));
            }
            foreach (['--jm-text', '--jm-muted'] as $name) {
                static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme[$name] ?? ''), $row), $name . ' on a row, ' . implode(', ', $selectors));
            }
            foreach (['--jm-ok', '--jm-warn', '--jm-bad-strong', '--jm-muted'] as $name) {
                static::assertGreaterThanOrEqual(3.0, self::contrast(self::colour($theme[$name] ?? ''), $card), 'a dot, ' . $name . ', ' . implode(', ', $selectors));
            }
            static::assertNotSame($card, self::colour($theme['--jm-bg'] ?? ''), 'a card stands out from the ground of a modal');
        }
    }

    public function testUnderEasyAdminTheCardsTakeItsGreysItsSpacesItsBadgesAndTheTonesOfItsDots(): void
    {
        $easyAdmin = static function (string $selector): array {
            $declarations = [];
            foreach (self::rules('jmonitor-easyadmin.css') as $rule) {
                if (\in_array($selector, $rule['selectors'], true)) {
                    array_push($declarations, ...$rule['declarations']);
                }
            }

            return $declarations;
        };

        static::assertContains(['--jm-flat-bg', 'color-mix(in oklab, var(--text-color) 4%, var(--content-bg))'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-flat-strong-bg', 'color-mix(in oklab, var(--text-color) 8%, var(--content-bg))'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-card-head-bg', 'var(--form-fieldset-frame-bg)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-border', 'var(--border-color)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-border-subtle', 'var(--table-cell-border-color)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-muted', 'color-mix(in oklab, var(--text-muted) 85%, var(--text-color))'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-ok', 'var(--badge-success-tone)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        foreach (['.jm--easyadmin .jm-card', '.jm--easyadmin .jm-card__head', '.jm--easyadmin .jm-card__body'] as $selector) {
            static::assertSame([], $easyAdmin($selector), 'a card has one shape on every host');
        }
        static::assertSame([], array_filter($easyAdmin('.jm.jm--easyadmin[data-jm-theme]'), static fn(array $declaration): bool => $declaration[0] === '--jm-card-dot-warn'), 'a warning gauge takes the colour of the text of a warning, the tone of EasyAdmin has 1.9:1 on white');
        static::assertContains(['--jm-card-dot-bad', 'var(--badge-danger-tone)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertSame([['border-color', 'color-mix(in srgb, var(--badge-success-tone) var(--badge-tint-border-amount), transparent)']], $easyAdmin('.jm--easyadmin .jm-tag.jm-tag--ok'));
    }

    public function testEveryBadgeHasTheShapeOfABadgeOfEasyAdminTwentyPixelsHigh(): void
    {
        $shape = [['display', 'inline-flex'], ['align-items', 'center'], ['justify-content', 'center'], ['padding', '1px 6px'], ['border', '1px solid var(--jm-border)'], ['border-radius', '6px'], ['font-size', '12px'], ['font-weight', '400'], ['letter-spacing', 'normal'], ['line-height', '16px'], ['white-space', 'nowrap']];
        foreach (['.jm-tag', '.jm-mark'] as $badge) {
            static::assertSame($shape, \array_slice(self::declarationsOf($badge, null), 0, \count($shape)), $badge);
        }
        static::assertSame(20.0, self::badgeHeight());

        static::assertSame([['flex', 'none'], ['background', 'var(--jm-surface-strong)'], ['color', 'var(--jm-muted)']], \array_slice(self::declarationsOf('.jm-mark', null), \count($shape)));
        static::assertSame($shape, self::declarationsOf('.jm-tag', null));

        $method = array_column(self::declarationsOf('.jm-method', null), 1, 0);
        static::assertSame('6px', $method['border-radius']);
        static::assertSame('16px', $method['line-height']);
        static::assertSame('var(--jm-font-mono)', $method['font-family']);
        static::assertSame('400', $method['font-weight']);
        static::assertArrayNotHasKey('border', $method);
        static::assertSame(20.0, 2 * (float) explode(' ', $method['padding'])[0] + (float) $method['line-height'], 'a method is as high as a badge');
    }

    public function testNoRuleButTheShapeOfABadgeSizesOneAndNoneIsAPill(): void
    {
        foreach (self::rules() as $rule) {
            $named = array_filter($rule['selectors'], static fn(string $selector): bool => preg_match(self::BADGE, $selector) === 1);
            if ($named === []) {
                continue;
            }
            foreach ($rule['declarations'] as [$property, $value]) {
                static::assertStringNotContainsString('999px', $value, implode(', ', $rule['selectors']));
                if ($rule['selectors'] === ['.jm-tag', '.jm-mark'] || $rule['selectors'] === ['.jm-method']) {
                    continue;
                }
                static::assertNotContains($property, self::BADGE_SIZING, implode(', ', $rule['selectors']) . ' { ' . $property . ' }');
            }
        }
    }

    public function testUnderEasyAdminEveryBadgeTakesTheRadiusAndTheSizeOfItsBadgesAndKeepsItsRegularWeight(): void
    {
        $easyAdmin = self::rules('jmonitor-easyadmin.css');
        $shape = array_values(array_filter($easyAdmin, static fn(array $rule): bool => \in_array('.jm--easyadmin .jm-tag', $rule['selectors'], true)));

        static::assertCount(1, $shape);
        static::assertSame(['.jm--easyadmin .jm-tag', '.jm--easyadmin .jm-mark', '.jm--easyadmin .jm-method'], $shape[0]['selectors']);
        static::assertSame([['border-radius', 'var(--badge-border-radius)'], ['font-size', 'var(--font-size-xs)']], $shape[0]['declarations']);

        foreach ($easyAdmin as $rule) {
            foreach ($rule['declarations'] as [, $value]) {
                static::assertStringNotContainsString('999px', $value, implode(', ', $rule['selectors']));
            }
            if ($rule !== $shape[0]) {
                foreach ($rule['selectors'] as $selector) {
                    if (preg_match(self::BADGE, $selector) === 1) {
                        foreach (array_column($rule['declarations'], 0) as $property) {
                            static::assertNotContains($property, self::BADGE_SIZING, $selector . ' { ' . $property . ' }');
                        }
                    }
                }
            }
        }
    }

    public function testTheMarkOfTheWarningsOfTheCountersStandsOutOfTheHeader(): void
    {
        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $header = self::over(self::colour($theme['--jm-header-bg'] ?? ''), self::colour($theme['--jm-bg'] ?? ''));

            static::assertGreaterThanOrEqual(3.0, self::contrast(self::colour($theme['--jm-warn'] ?? ''), $header), implode(', ', $selectors));
        }
    }

    public function testUnderEasyAdminTheActionsOfTheHeaderHaveTheHeightOfItsControls(): void
    {
        $easyAdmin = static function (string $selector): array {
            $declarations = [];
            foreach (self::rules('jmonitor-easyadmin.css') as $rule) {
                if (\in_array($selector, $rule['selectors'], true)) {
                    array_push($declarations, ...$rule['declarations']);
                }
            }

            return array_column($declarations, 1, 0);
        };

        static::assertSame('var(--ea-control-height)', $easyAdmin('.jm--easyadmin .jm-toolbar')['min-height']);
        static::assertSame(['nowrap', '0'], [$easyAdmin('.jm--easyadmin .jm-toolbar')['flex-wrap'], $easyAdmin('.jm--easyadmin .jm-toolbar')['min-width']], 'the actions keep one line, whatever the screen');
        static::assertSame(['flex' => 'none'], $easyAdmin('.jm--easyadmin .jm-toolbar > *'));
        static::assertSame(['flex' => '0 1 auto', 'min-width' => '0', 'overflow' => 'hidden', 'text-overflow' => 'ellipsis', 'white-space' => 'nowrap'], $easyAdmin('.jm--easyadmin .jm-toolbar > .jm-toolbar__note'), 'the note gives way first, its whole text read on hover');
        static::assertSame(['flex' => '0 1 auto', 'min-width' => '0'], $easyAdmin('.jm--easyadmin .jm-toolbar > .jm-live'));
        static::assertSame('var(--jm-toolbar-gap, var(--ea-sp-6))', $easyAdmin('.jm--easyadmin .jm-toolbar')['gap']);
        static::assertSame([['--jm-toolbar-gap', '4px']], self::declarationsOf('.jm', '@media (max-width: 400px)'), 'Live keeps its word down to 360 px');
        static::assertSame([['padding-inline', '5px']], self::declarationsOf('.jm-segmented__item', '@media (max-width: 400px)'));
        static::assertSame('0', $easyAdmin('.jm.jm--easyadmin[data-jm-theme]')['min-width'], 'the actions give way inside the header of EasyAdmin instead of widening the page');
        static::assertStringContainsString('<span class="jm-toolbar__note" title="Read right now, no period">Read right now, no period</span>', (string) file_get_contents(__DIR__ . '/../../templates/dashboard/_toolbar.html.twig'));
        static::assertSame(['var(--ea-control-height)', 'var(--button-border-radius)'], [$easyAdmin('.jm.jm--easyadmin[data-jm-theme]')['--jm-control-height'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]')['--jm-control-radius']]);
        static::assertSame('var(--ea-control-height)', $easyAdmin('.jm--easyadmin .jm-button')['height']);
        static::assertArrayNotHasKey('min-height', $easyAdmin('.jm--easyadmin .jm-button'));
    }

    public function testTheControlsOfTheHeaderShareOneHeightOneRadiusAndOneGround(): void
    {
        foreach (['.jm .jm-raised__toggle' => 'min-height', '.jm-segmented' => 'height', '.jm-live' => 'min-height', '.jm .jm-toolbar__icon' => 'height'] as $selector => $height) {
            $declarations = array_column(self::declarationsOf($selector, null), 1, 0);

            static::assertSame(
                ['var(--jm-control-height)', 'var(--jm-control-radius)', '1px solid var(--jm-border)', 'var(--jm-surface)'],
                [$declarations[$height], $declarations['border-radius'], $declarations['border'], $declarations['background']],
                $selector,
            );
        }
    }

    private static function badgeHeight(): float
    {
        $shape = array_column(self::declarationsOf('.jm-tag', null), 1, 0);
        $padding = (float) explode(' ', $shape['padding'])[0];
        $border = (float) explode(' ', $shape['border'])[0];

        return 2 * $padding + 2 * $border + (float) $shape['line-height'];
    }

    private static function withoutHostAncestor(string $selector): string
    {
        foreach (self::HOST_ANCESTORS as $ancestor) {
            if (str_starts_with($selector, $ancestor)) {
                return substr($selector, \strlen($ancestor));
            }
        }

        return $selector;
    }

    /**
     * @param list<array{at: string|null, keyframes: bool, selectors: list<string>, declarations: list<array{string, string}>}> $rules
     *
     * @return list<string>
     */
    private static function selectorsIn(array $rules, ?string $at): array
    {
        $selectors = [];
        foreach ($rules as $rule) {
            if ($rule['at'] === $at) {
                array_push($selectors, ...$rule['selectors']);
            }
        }

        return $selectors;
    }

    /**
     * @return list<array{string, string}> the declarations of every rule that lists $selector, in $at
     */
    private static function declarationsOf(string $selector, ?string $at): array
    {
        $found = [];
        foreach (self::rules() as $rule) {
            if ($rule['at'] === $at && \in_array($selector, $rule['selectors'], true)) {
                array_push($found, ...$rule['declarations']);
            }
        }

        return $found;
    }

    /**
     * @param list<string> $selectors
     *
     * @return array<string, string>
     */
    private static function theme(array $selectors): array
    {
        $variables = [];
        foreach (self::rules() as $rule) {
            if ($rule['at'] === null && $rule['selectors'] === $selectors) {
                foreach ($rule['declarations'] as [$property, $value]) {
                    if (str_starts_with($property, '--jm-')) {
                        $variables[$property] = $value;
                    }
                }
            }
        }

        return $variables;
    }

    /**
     * @return list<array{at: string|null, keyframes: bool, selectors: list<string>, declarations: list<array{string, string}>}>
     */
    private static function rules(string $file = 'jmonitor.css'): array
    {
        $css = file_get_contents(__DIR__ . '/../../public/' . $file);
        static::assertIsString($css);
        $css = preg_replace('~/\*.*?\*/~s', '', $css) ?? '';

        $rules = [];
        foreach (self::blocks($css) as [$prelude, $body]) {
            if (!str_starts_with($prelude, '@')) {
                $rules[] = self::rule($prelude, $body, null);
                continue;
            }

            if (!str_starts_with($prelude, '@media ') && !str_starts_with($prelude, '@container ') && !str_starts_with($prelude, '@keyframes ') && $prelude !== '@starting-style') {
                throw new \RuntimeException('Unsupported at-rule: ' . $prelude);
            }

            foreach (self::blocks($body) as [$inner, $innerBody]) {
                if (str_starts_with($inner, '@')) {
                    throw new \RuntimeException('Nested at-rule: ' . $inner);
                }

                $rules[] = self::rule($inner, $innerBody, $prelude);
            }
        }

        return $rules;
    }

    /**
     * @return array{at: string|null, keyframes: bool, selectors: list<string>, declarations: list<array{string, string}>}
     */
    private static function rule(string $prelude, string $body, ?string $at): array
    {
        if (str_contains($body, '{')) {
            throw new \RuntimeException('Nested block in ' . $prelude);
        }

        $declarations = [];
        foreach (self::split($body, ';') as $declaration) {
            $colon = strpos($declaration, ':');
            if ($colon === false) {
                throw new \RuntimeException('Malformed declaration in ' . $prelude . ': ' . $declaration);
            }

            $declarations[] = [trim(substr($declaration, 0, $colon)), trim(substr($declaration, $colon + 1))];
        }

        return [
            'at' => $at,
            'keyframes' => $at !== null && str_starts_with($at, '@keyframes '),
            'selectors' => self::split($prelude, ','),
            'declarations' => $declarations,
        ];
    }

    /**
     * @return list<array{string, string}> prelude and body of each block, in order
     */
    private static function blocks(string $css): array
    {
        $blocks = [];
        $start = 0;
        $length = \strlen($css);

        for ($i = 0; $i < $length; ++$i) {
            $char = $css[$i];
            if ($char === '"' || $char === "'") {
                $i = self::endOfString($css, $i);
            } elseif ($char === '}' || $char === ';') {
                throw new \RuntimeException(\sprintf('Unexpected "%s" at offset %d', $char, $i));
            } elseif ($char === '{') {
                $end = self::closingBrace($css, $i);
                $blocks[] = [self::normalize(substr($css, $start, $i - $start)), substr($css, $i + 1, $end - $i - 1)];
                $i = $end;
                $start = $end + 1;
            }
        }

        if (trim(substr($css, $start)) !== '') {
            throw new \RuntimeException('Trailing content: ' . trim(substr($css, $start)));
        }

        return $blocks;
    }

    private static function closingBrace(string $css, int $open): int
    {
        $depth = 0;
        $length = \strlen($css);

        for ($i = $open; $i < $length; ++$i) {
            $char = $css[$i];
            if ($char === '"' || $char === "'") {
                $i = self::endOfString($css, $i);
            } elseif ($char === '{') {
                ++$depth;
            } elseif ($char === '}' && --$depth === 0) {
                return $i;
            }
        }

        throw new \RuntimeException(\sprintf('Unclosed "{" at offset %d', $open));
    }

    private static function endOfString(string $css, int $open): int
    {
        $end = strpos($css, $css[$open], $open + 1);
        if ($end === false) {
            throw new \RuntimeException(\sprintf('Unclosed string at offset %d', $open));
        }

        return $end;
    }

    /**
     * The colour the cascade gives to the last element of the chain, outside any at-rule and any user state.
     *
     * @param non-empty-list<array{tag: ?string, classes: list<string>, attributes: array<string, ?string>, where: list<string>, not: list<string>, other: bool}> $chain
     */
    private static function colourOf(array $chain): ?string
    {
        $winner = null;
        $best = [-1, -1, -1];

        foreach (self::rules() as $rule) {
            $colour = null;
            foreach ($rule['declarations'] as [$property, $value]) {
                if ($property === 'color') {
                    $colour = $value;
                }
            }

            if ($rule['at'] !== null || $colour === null) {
                continue;
            }

            foreach ($rule['selectors'] as $selector) {
                $parts = self::split((string) preg_replace('/\s*([>+~])\s*/', ' $1 ', $selector), ' ');
                $specificity = self::specificity($parts);
                if ($specificity >= $best && self::selectorMatches($parts, $chain)) {
                    $best = $specificity;
                    $winner = $colour;
                }
            }
        }

        return $winner;
    }

    /**
     * @param list<string>                                                                                                                    $parts compounds and combinators
     * @param list<array{tag: ?string, classes: list<string>, attributes: array<string, ?string>, where: list<string>, not: list<string>, other: bool}> $chain
     */
    private static function selectorMatches(array $parts, array $chain): bool
    {
        $compound = array_pop($parts);
        $element = array_pop($chain);

        if ($compound === null || $element === null || !self::compoundMatches(self::compound($compound), $element)) {
            return false;
        }

        if ($parts === []) {
            return true;
        }

        $combinator = end($parts);
        if ($combinator === '>') {
            array_pop($parts);

            return self::selectorMatches($parts, $chain);
        }

        if (\in_array($combinator, ['+', '~'], true)) {
            return false;
        }

        while ($chain !== []) {
            if (self::selectorMatches($parts, $chain)) {
                return true;
            }
            array_pop($chain);
        }

        return false;
    }

    /**
     * @param array{tag: ?string, classes: list<string>, attributes: array<string, ?string>, where: list<string>, not: list<string>, other: bool} $compound
     * @param array{tag: ?string, classes: list<string>, attributes: array<string, ?string>, where: list<string>, not: list<string>, other: bool} $element
     */
    private static function compoundMatches(array $compound, array $element): bool
    {
        if ($compound['other'] || ($compound['tag'] !== null && $compound['tag'] !== '*' && $compound['tag'] !== $element['tag'])) {
            return false;
        }

        foreach ($compound['classes'] as $class) {
            if (!\in_array($class, $element['classes'], true)) {
                return false;
            }
        }

        foreach ($compound['attributes'] as $name => $value) {
            if (!\array_key_exists($name, $element['attributes']) || ($value !== null && $element['attributes'][$name] !== $value)) {
                return false;
            }
        }

        foreach ($compound['where'] as $list) {
            if (array_filter(self::split($list, ','), static fn(string $alternative): bool => self::compoundMatches(self::compound($alternative), $element)) === []) {
                return false;
            }
        }

        foreach ($compound['not'] as $list) {
            if (array_filter(self::split($list, ','), static fn(string $alternative): bool => self::compoundMatches(self::compound($alternative), $element)) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{tag: ?string, classes: list<string>, attributes: array<string, ?string>, where: list<string>, not: list<string>, other: bool} other: a pseudo-class or a pseudo-element this test does not read
     */
    private static function compound(string $text): array
    {
        $compound = ['tag' => null, 'classes' => [], 'attributes' => [], 'where' => [], 'not' => [], 'other' => false];

        preg_match_all('/\G(?:(?<tag>[a-z][a-z0-9]*|\*)|\.(?<class>[a-zA-Z0-9_-]+)|\[(?<attribute>[a-z-]+)(?:="(?<value>[^"]*)")?\]|:(?<function>where|is|not|has)\((?<inner>(?:[^()]|\((?&inner)\))*)\)|(?<pseudo>::?[a-z-]+(?:\([^)]*\))?))/', $text, $matches, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
        static::assertSame($text, implode('', array_map(static fn(array $match): string => (string) $match[0], $matches)), 'Unread selector: ' . $text);

        foreach ($matches as $match) {
            match (true) {
                $match['tag'] !== null => $compound['tag'] = $match['tag'],
                $match['class'] !== null => $compound['classes'][] = $match['class'],
                $match['attribute'] !== null => $compound['attributes'][$match['attribute']] = $match['value'],
                $match['function'] === 'not' => $compound['not'][] = (string) $match['inner'],
                $match['function'] === 'where', $match['function'] === 'is' => $compound['where'][] = (string) $match['inner'],
                default => $compound['other'] = true,
            };
        }

        return $compound;
    }

    /**
     * @param list<string> $parts compounds and combinators
     *
     * @return array{int, int, int}
     */
    private static function specificity(array $parts): array
    {
        $specificity = [0, 0, 0];

        foreach ($parts as $part) {
            if (\in_array($part, ['>', '+', '~'], true)) {
                continue;
            }

            $compound = self::compound($part);
            $specificity[2] += $compound['tag'] !== null && $compound['tag'] !== '*' ? 1 : 0;
            $specificity[1] += \count($compound['classes']) + \count($compound['attributes']);
            preg_match_all('/(?<!:):(?!where\(|is\(|not\(|has\()[a-z-]+/', $part, $pseudo);
            $specificity[1] += \count($pseudo[0]);
            foreach ($compound['not'] as $list) {
                $inner = array_map(static fn(string $alternative): array => self::specificity([$alternative]), self::split($list, ','));
                $specificity = array_map(static fn(int $a, int $b): int => $a + $b, $specificity, max($inner));
            }
        }

        return $specificity;
    }

    /**
     * @return list<string> the non-empty parts of $text cut at each $separator outside strings and parentheses
     */
    private static function split(string $text, string $separator): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        $length = \strlen($text);

        for ($i = 0; $i < $length; ++$i) {
            $char = $text[$i];
            if ($char === '"' || $char === "'") {
                $i = self::endOfString($text, $i);
            } elseif ($char === '(' || $char === '[') {
                ++$depth;
            } elseif ($char === ')' || $char === ']') {
                --$depth;
            } elseif ($char === $separator && $depth === 0) {
                $parts[] = substr($text, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($text, $start);

        return array_values(array_filter(array_map(self::normalize(...), $parts), static fn(string $part): bool => $part !== ''));
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /**
     * @return array{float, float, float, float} red, green and blue from 0 to 255, alpha from 0 to 1
     */
    private static function colour(string $value): array
    {
        if (preg_match('/^#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value, $match) === 1) {
            $hex = \strlen($match[1]) <= 4 ? preg_replace('/./', '$0$0', $match[1]) ?? '' : $match[1];
            $channels = array_map(hexdec(...), str_split($hex . (\strlen($hex) === 6 ? 'ff' : ''), 2));

            return [(float) $channels[0], (float) $channels[1], (float) $channels[2], (float) $channels[3] / 255];
        }

        if (preg_match('/^rgba?\(\s*([\d.]+)[\s,]+([\d.]+)[\s,]+([\d.]+)\s*(?:[,\/]\s*([\d.]+)\s*)?\)$/i', $value, $match) === 1) {
            return [(float) $match[1], (float) $match[2], (float) $match[3], isset($match[4]) ? (float) $match[4] : 1.0];
        }

        static::fail('Not a colour this test reads: "' . $value . '"');
    }

    /**
     * @param array{float, float, float, float} $colour
     * @param array{float, float, float, float} $background
     *
     * @return array{float, float, float, float}
     */
    private static function over(array $colour, array $background): array
    {
        $alpha = $colour[3];

        return [
            $colour[0] * $alpha + $background[0] * (1 - $alpha),
            $colour[1] * $alpha + $background[1] * (1 - $alpha),
            $colour[2] * $alpha + $background[2] * (1 - $alpha),
            1.0,
        ];
    }

    /**
     * @param array{float, float, float, float} $a
     * @param array{float, float, float, float} $b
     */
    private static function contrast(array $a, array $b): float
    {
        $lighter = max(self::luminance($a), self::luminance($b));
        $darker = min(self::luminance($a), self::luminance($b));

        return ($lighter + .05) / ($darker + .05);
    }

    /**
     * @param array{float, float, float, float} $colour
     */
    private static function luminance(array $colour): float
    {
        $linear = array_map(
            static fn(float $channel): float => $channel / 255 <= .04045 ? $channel / 255 / 12.92 : (($channel / 255 + .055) / 1.055) ** 2.4,
            \array_slice($colour, 0, 3),
        );

        return .2126 * $linear[0] + .7152 * $linear[1] + .0722 * $linear[2];
    }
}
