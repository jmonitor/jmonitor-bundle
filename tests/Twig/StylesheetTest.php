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
    private const DRAWING_TAGS = ['svg', 'defs', 'linearGradient', 'stop', 'rect', 'line', 'polyline', 'circle', 'path'];
    private const BADGE = '/\\.jm-(?:tag|mark|nav__badge|method)(?:--[a-z]+)?(?![a-z0-9_-])/';
    private const BADGE_SIZING = ['padding', 'border-radius', 'font-size', 'font-weight', 'letter-spacing', 'line-height', 'height', 'min-height', 'display'];
    private const TAGS_WITHOUT_BOX_DEFAULTS = ['template', 'section', 'article', 'nav', 'form', 'label', 'strong'];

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
                static::assertMatchesRegularExpression('/^(?:\.jm\.jm--easyadmin\[data-jm-theme\]$|\.jm--easyadmin )/', $selector);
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

        static::assertContains(['background', 'transparent'], self::declarationsOf('.jm-live[data-jm-live-state="paused"]', null));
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

    public function testForcedColorsCoverTheMarksAndTheBars(): void
    {
        $rules = array_filter(self::rules(), static fn(array $rule): bool => $rule['at'] === '@media (forced-colors: active)');

        foreach (['.jm-mark' => ['CanvasText'], '.jm-fbox' => ['CanvasText', 'Highlight']] as $block => $colours) {
            foreach ($colours as $colour) {
                $found = array_filter($rules, static fn(array $rule): bool => array_filter($rule['selectors'], static fn(string $selector): bool => str_contains($selector, $block)) !== []
                    && array_filter($rule['declarations'], static fn(array $declaration): bool => str_contains($declaration[1], $colour)) !== []);

                static::assertNotEmpty($found, $block . ' ' . $colour);
            }
        }
    }

    public function testTheTwoTonesOfTheNavigationBadgeAreTintedAndForcedColoursFillTheCriticalOne(): void
    {
        $declarations = static function (string $selector, ?string $at): array {
            $found = [];
            foreach (self::rules() as $rule) {
                if ($rule['at'] === $at && \in_array($selector, $rule['selectors'], true)) {
                    array_push($found, ...$rule['declarations']);
                }
            }

            return $found;
        };

        static::assertSame([['border-color', 'var(--jm-warn-border)'], ['background', 'var(--jm-warn-bg)'], ['color', 'var(--jm-warn)']], $declarations('.jm-nav__badge--warn', null));
        static::assertSame([['border-color', 'var(--jm-bad-border)'], ['background', 'var(--jm-bad-bg)'], ['color', 'var(--jm-bad)']], $declarations('.jm-nav__badge--bad', null));
        static::assertContains(['background', 'Highlight'], $declarations('.jm-nav__badge--bad', '@media (forced-colors: active)'));
        static::assertContains(['border-color', 'CanvasText'], $declarations('.jm-nav__badge', '@media (forced-colors: active)'));
        static::assertSame([['display', 'inline-flex'], ['gap', '4px']], $declarations('.jm-nav__badges', null));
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

    public function testAnAnchorStopsJustUnderTheHeaderWhoseRowsNeverWrap(): void
    {
        $margins = [];
        foreach ([null, '@media (max-width: 720px)'] as $at) {
            $margins[] = array_column(self::declarationsOf('body.jm .jm-part', $at), 1, 0)['scroll-margin-top'] ?? null;
        }

        static::assertSame(['133px', '16px'], $margins, 'the header measures 112 px above 720 px, its brand and its toolbar on one row above its tabs');
        $tabs = array_column(self::declarationsOf('.jm-subnav', null), 1, 0);
        static::assertSame(['nowrap', 'auto', '0'], [$tabs['flex-wrap'], $tabs['overflow-x'], $tabs['min-width']], 'the tabs scroll sideways rather than wrap, so that the height of the header does not depend on the number of screens');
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

    public function testAScreenOfTheSpaceIsALinkAndTheCurrentOrHoveredOneIsUnderlined(): void
    {
        $tab = array_column(self::declarationsOf('.jm-subnav__item', null), 1, 0);
        $underlined = [['color', 'var(--jm-text-strong)'], ['box-shadow', 'inset 0 -2px 0 var(--jm-primary-light)']];

        static::assertSame(['display' => 'inline-flex', 'align-items' => 'center', 'gap' => '8px', 'padding' => '8px 10px 9px', 'border' => '0', 'border-radius' => '0', 'color' => 'var(--jm-muted)', 'font-size' => '13px', 'font-weight' => '500', 'text-decoration' => 'none', 'white-space' => 'nowrap'], $tab);
        static::assertSame($underlined, self::declarationsOf('.jm-subnav__item:hover', null));
        static::assertSame($underlined, self::declarationsOf('.jm-subnav__item[aria-current="page"]', null));
        static::assertSame([['border-radius', '6px']], self::declarationsOf('.jm-subnav__item:focus-visible', null));
        static::assertSame([['color', 'var(--jm-faint)']], self::declarationsOf('.jm-subnav__item .jm-icon', null));
        static::assertSame([['color', 'var(--jm-primary-light)']], self::declarationsOf('.jm-subnav__item:hover .jm-icon', null));
        static::assertSame([['color', 'var(--jm-primary-light)']], self::declarationsOf('.jm-subnav__item[aria-current="page"] .jm-icon', null));
        static::assertSame([['display', 'flex'], ['flex-wrap', 'nowrap'], ['gap', '4px'], ['min-width', '0'], ['margin', '-4px'], ['padding', '4px'], ['overflow-x', 'auto'], ['scrollbar-width', 'none']], self::declarationsOf('.jm-subnav', null), 'the row scrolls sideways, with room for the focus ring');
    }

    public function testAnIconKeepsItsSizeInItsCard(): void
    {
        static::assertSame([['flex', 'none']], self::declarationsOf('.jm-icon', null));
        static::assertSame([['width', '16px'], ['height', '16px']], self::declarationsOf('.jm-icon--line', null));
        static::assertSame([['width', '18px'], ['height', '18px']], self::declarationsOf('.jm-icon--logo', null));
    }

    public function testNoRuleDrawsALineUnderTheTabs(): void
    {
        foreach ([null, '@media (max-width: 720px)', '@media (forced-colors: active)'] as $at) {
            foreach (['.jm-header__screens', '.jm-subnav', '.jm-subnav__item', '.jm-subnav__item[aria-current="page"]'] as $selector) {
                $properties = array_column(self::declarationsOf($selector, $at), 0);

                static::assertSame([], array_values(array_filter($properties, static fn(string $property): bool => str_starts_with($property, 'border-bottom') || $property === 'margin-bottom')), $selector . ' ' . $at);
            }
        }
    }

    public function testOnANarrowScreenTheCardsScrollOnOneLine(): void
    {
        $nav = array_column(self::declarationsOf('.jm-subnav', '@media (max-width: 720px)'), 1, 0);

        static::assertSame('nowrap', $nav['flex-wrap'] ?? null);
        static::assertSame('auto', $nav['overflow-x'] ?? null);
        static::assertSame('calc(100% + 2 * var(--jm-gutter))', $nav['width'] ?? null);
        static::assertSame('-4px calc(-1 * var(--jm-gutter))', $nav['margin'] ?? null);
        static::assertSame('4px var(--jm-gutter)', $nav['padding'] ?? null);
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-subnav::-webkit-scrollbar', '@media (max-width: 720px)'));
    }

    public function testTheScreensOfTheSpaceAreASecondRowOfTheHeaderThatTakesNoRoomWhenEmpty(): void
    {
        static::assertSame([['max-width', 'var(--jm-max-width)'], ['margin', '-2px auto 0'], ['padding', '0 var(--jm-gutter) 14px']], self::declarationsOf('.jm-header__screens', null));
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-header__screens:empty', null));
        static::assertSame([['border-bottom', '1px solid var(--jm-border)']], self::declarationsOf('.jm-header', null), 'one line under the header, below both rows');
        foreach ([[null, '28px'], ['@media (max-width: 720px)', '20px']] as [$at, $padding]) {
            $main = array_column(self::declarationsOf('.jm-main', $at), 1, 0);

            static::assertSame($padding, $main['padding-top'] ?? explode(' ', $main['padding'] ?? '')[0], (string) $at);
        }
        static::assertStringContainsString('<div class="jm-header__screens" data-jm-slot="subnav">{% if page.tabs %}{{ include(', (string) file_get_contents(__DIR__ . '/../../templates/dashboard/page.html.twig'), 'nothing but the cards in the slot, so that it is empty without them');
    }

    public function testForcedColorsOutlineOnlyTheCurrentTab(): void
    {
        $at = '@media (forced-colors: active)';

        static::assertSame([['outline', '1px solid CanvasText']], self::declarationsOf('.jm-subnav__item[aria-current="page"]', $at));
        static::assertSame([], self::declarationsOf('.jm-subnav__item', $at));
        static::assertSame([['text-decoration', 'underline 2px'], ['text-underline-offset', '4px']], self::declarationsOf('.jm-subnav__item[aria-current="page"] > span:not([class])', $at), 'the name of the current tab is underlined, where its pill or its underline is not drawn');
    }

    public function testForcedColorsKeepTheFullFocusRingOnTheCurrentTab(): void
    {
        $at = '@media (forced-colors: active)';

        static::assertSame([['outline', '2px solid var(--jm-focus)'], ['outline-offset', '2px'], ['border-radius', '4px']], self::declarationsOf('.jm :focus-visible', null));
        static::assertSame([['outline', '1px solid CanvasText']], self::declarationsOf('.jm-subnav__item[aria-current="page"]', $at));
        static::assertSame([['outline-width', '2px']], self::declarationsOf('.jm-subnav__item[aria-current="page"]:focus-visible', $at));
    }

    public function testForcedColorsDrawTheIconOfACardInTheColourOfItsText(): void
    {
        $at = '@media (forced-colors: active)';

        static::assertSame([['color', 'inherit']], self::declarationsOf('.jm-subnav__item .jm-icon', $at));
        static::assertSame([['color', 'inherit']], self::declarationsOf('.jm-subnav__item:hover .jm-icon', $at));
        static::assertSame([['color', 'inherit']], self::declarationsOf('.jm-subnav__item[aria-current="page"] .jm-icon', $at));
    }

    public function testTheCardsKeepTheirWordsReadable(): void
    {
        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $page = self::colour($theme['--jm-bg'] ?? '');
            $rest = self::over(self::colour($theme['--jm-surface-hover'] ?? ''), $page);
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
        $tabs = ['div.jm', 'div.jm-header', 'div.jm-header__screens', 'nav.jm-subnav'];

        yield 'tab' => [[...$tabs, 'a.jm-subnav__item'], 'var(--jm-muted)'];
        yield 'current tab' => [[...$tabs, 'a.jm-subnav__item[aria-current="page"]'], 'var(--jm-text-strong)'];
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

    public function testANestedRowIsIndentedOnAFainterBackground(): void
    {
        static::assertSame([['background', 'var(--jm-surface-strong)']], self::declarationsOf('.jm-table tbody .jm-row--nested > *', null));
        static::assertSame([['background', 'var(--jm-surface-hover)']], self::declarationsOf('.jm-table tbody tr:hover > *', null), 'A hovered nested row changes its background.');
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
        static::assertContains('.jm-columns__grid', self::selectorsIn(self::rules(), '@container jm-columns (width >= 760px)'));
    }

    public function testTheWordPeriodShowsOnlyFrom1500Pixels(): void
    {
        $hidden = [];
        foreach (self::rules() as $rule) {
            if (\in_array('.jm-period__label', $rule['selectors'], true) && \in_array('display', array_column($rule['declarations'], 0), true)) {
                $hidden[] = $rule['at'];
            }
        }

        static::assertSame(['@media (max-width: 1499px)'], $hidden);
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-period__label', '@media (max-width: 1499px)'));
    }

    public function testNoClassOfAHeadingOfTheOverviewSetsAMarginTheResetWouldOverride(): void
    {
        static::assertSame([['margin', '0']], self::declarationsOf('.jm h2', null));
        static::assertSame([], array_filter(self::declarationsOf('.jm-heading__title', null), static fn(array $declaration): bool => str_starts_with($declaration[0], 'margin')));
    }

    public function testTheTilesAndTheBareTableAreStyledUnderJm(): void
    {
        $selectors = [];
        foreach (self::rules() as $rule) {
            array_push($selectors, ...$rule['selectors']);
        }

        foreach (['.jm-tiles', '.jm-tile', '.jm-tile--series', '.jm-tile--zero', '.jm-tile--warn', '.jm-tile--bad', '.jm-tile__figure', '.jm-tile__line', '.jm-tile__label', '.jm-tile__value'] as $class) {
            static::assertNotEmpty(array_filter($selectors, static fn(string $selector): bool => preg_match('/' . preg_quote($class, '/') . '(?![a-z0-9_-])/', $selector) === 1), $class);
        }
    }

    public function testTheTilesWrapAndFillTheirRow(): void
    {
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['gap', '12px'], ['margin-bottom', '20px']], self::declarationsOf('.jm-tiles', null));
        static::assertContains(['flex', '1 0 auto'], self::declarationsOf('.jm-tile', null), 'a tile takes the width of its content and shares what its row leaves');
        static::assertContains(['min-width', '132px'], self::declarationsOf('.jm-tile', null));
        static::assertSame([['flex', '1000 1 200px']], self::declarationsOf('.jm-tile--series', null), 'the tile with a curve takes nearly all the room left on its row; five tiles stand on one row of 917 px');
        static::assertContains(['min-width', '168px'], self::declarationsOf('.jm-tile--warn', null));
        static::assertContains(['min-width', '168px'], self::declarationsOf('.jm-tile--bad', null));
        static::assertContains(['flex', '1 1 0'], self::declarationsOf('.jm-tile .jm-sparkline', null));
        static::assertContains(['max-width', 'none'], self::declarationsOf('.jm-tile .jm-sparkline', null));
    }

    public function testTheTilesOfATiledSectionKeepTheWidthOfTheirContentWithoutHas(): void
    {
        static::assertSame([['margin-bottom', '0']], self::declarationsOf('.jm-tiles--fit', null));
        static::assertSame([['flex', '0 0 auto']], self::declarationsOf('.jm-tiles--fit > .jm-tile', null), 'set by the template, so that the rows of Requests and Queries keep sharing their width');
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, 'jm-tiles--fit') || str_contains($selector, 'jm-tiles--compact') || str_contains($selector, 'jm-part')) {
                    static::assertStringNotContainsString(':has(', $selector);
                }
            }
        }
    }

    public function testARowWithoutCurveOutsideASectionKeepsTheWidthOfItsContentAndItsMarginWithoutHas(): void
    {
        static::assertSame([['flex', '0 0 auto']], self::declarationsOf('.jm-tiles--compact > .jm-tile', null), 'set by the template on a row outside a section where no tile carries a curve');
        static::assertSame([], self::declarationsOf('.jm-tiles--compact', null), 'the row keeps the margin of a row outside a section');
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, 'jm-tiles--compact')) {
                    static::assertNull($rule['at'], $selector);
                    static::assertContains('.jm-tiles--fit > .jm-tile', $rule['selectors'], 'the tiles of a section and of this row hold the same way');
                }
            }
        }
    }

    public function testATiledSectionIsOneCardWhoseTilesAndTablesHaveNoFrameOfTheirOwn(): void
    {
        static::assertSame([['margin-top', '20px']], self::declarationsOf('.jm-part + .jm-part', null));
        static::assertSame([], self::declarationsOf('.jm-section + .jm-part', null), 'no screen shows both kinds of section');
        static::assertSame([], self::declarationsOf('.jm-part + .jm-section', null));
        static::assertSame([], self::declarationsOf('.jm-part', null), 'it takes the rules of the card it also is');
        static::assertSame([], self::declarationsOf('.jm-part__title', null), 'it takes the rules of the title of a card');
        static::assertSame([['gap', '0'], ['padding', '0']], self::declarationsOf('.jm .jm-part > .jm-part__body', null), 'its tiles and its tables reach the edges of the card');
        static::assertSame([['margin', '12px 16px']], self::declarationsOf('.jm-part__body > :not(.jm-tiles, .jm-panel)', null), 'another block keeps the margins of the body of a card');
        static::assertSame([['gap', '12px 0'], ['margin', '0'], ['padding', '12px 0'], ['overflow', 'hidden']], self::declarationsOf('.jm .jm-part .jm-tiles', null), 'a row that wraps keeps air between its lines and hides the line that would open each of them');
        static::assertSame([['min-width', '0'], ['margin-left', '-1px'], ['padding', '0 24px 0 16px'], ['border', '0'], ['border-left', '1px solid var(--jm-border-subtle)'], ['border-radius', '0'], ['background', 'none']], self::declarationsOf('.jm .jm-part .jm-tile', null));
        static::assertSame([], self::declarationsOf('.jm .jm-part .jm-tile + .jm-tile', null), 'the first tile of a line, not of the row, has no line');
        static::assertSame([['border-top', '1px solid var(--jm-border)']], self::declarationsOf('.jm-part__body > * + .jm-panel', null), 'a table that opens the body leans on the line under the head');
        static::assertSame([], self::declarationsOf('.jm-panel', null), 'outside a section, a table takes the rules of the card it also is');
    }

    public function testTheLabelOfATileIsInMutedNormalCaseAndItsValueInTabularFigures(): void
    {
        $label = self::declarationsOf('.jm .jm-tile__label', null);
        $value = self::declarationsOf('.jm .jm-tile__value', null);

        static::assertContains(['color', 'var(--jm-muted)'], $label);
        static::assertContains(['font-size', '13px'], $label);
        static::assertContains(['font-weight', '400'], $label);
        static::assertNotContains('text-transform', array_column($label, 0));
        static::assertContains(['color', 'var(--jm-text-strong)'], $value);
        static::assertContains(['font-size', '20px'], $value);
        static::assertContains(['font-weight', '500'], $value);
        static::assertContains(['font-variant-numeric', 'tabular-nums'], $value);
        static::assertSame([['color', 'var(--jm-muted)']], self::declarationsOf('.jm-tile--zero .jm-tile__value', null));
        foreach (['.jm-tile__label', '.jm-tile__value'] as $class) {
            static::assertSame([], self::declarationsOf($class, null), $class . ' sits on a heading or a paragraph: its rules go through .jm');
        }
    }

    public function testATallyIsATileThatStacksItsLabelOverItsFiguresAndShrinksWithoutHas(): void
    {
        static::assertSame([['flex-direction', 'column'], ['align-items', 'stretch'], ['justify-content', 'center'], ['gap', '2px']], self::declarationsOf('.jm-tally', null));
        static::assertSame([['flex', '0 1 auto']], self::declarationsOf('.jm-tiles > .jm-tally', null), 'a tally gives way before its row grows wider than the page');
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['align-items', 'baseline'], ['gap', '0 20px'], ['margin', '0']], self::declarationsOf('.jm-tally__figures', null));
        static::assertContains(['min-width', '0'], self::declarationsOf('.jm-tally__figure', null));
        static::assertContains(['min-width', '0'], self::declarationsOf('.jm-tally__name', null));
        static::assertContains(['overflow-wrap', 'anywhere'], self::declarationsOf('.jm-tally__name', null), 'a long name breaks, and counts as breakable when the tally shrinks');
        static::assertContains(['color', 'var(--jm-muted)'], self::declarationsOf('.jm-tally__name', null));
        static::assertContains(['font-family', 'var(--jm-font-mono)'], self::declarationsOf('.jm-tally__name', null));
        static::assertContains(['font-weight', '400'], self::declarationsOf('.jm-tally__name', null), 'a host page may set its terms in bold');
        static::assertSame([['margin', '0']], self::declarationsOf('.jm-tally__value', null));
        static::assertSame(self::declarationsOf('.jm-tile--zero .jm-tile__value', null), self::declarationsOf('.jm-tally__figure--zero .jm-tile__value', null));

        $selectors = [];
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, 'jm-tally')) {
                    static::assertNull($rule['at'], $selector);
                    static::assertStringNotContainsString(':has(', $selector);
                    $selectors[] = $selector;
                }
            }
        }

        static::assertSame(
            ['.jm-tally', '.jm-tiles > .jm-tally', '.jm-tally__head', '.jm-tally__head .jm-tag', '.jm-tally__figures', '.jm-tally__figure', '.jm-tally__name', '.jm-tally__value', '.jm-tally__figure--zero .jm-tile__value', '.jm .jm-tally__status'],
            $selectors,
        );
        $all = self::selectorsIn(self::rules(), null);
        static::assertGreaterThan(array_search('.jm-tiles--compact > .jm-tile', $all, true), array_search('.jm-tiles > .jm-tally', $all, true), 'at the same weight, the later rule lets the tally shrink');
        static::assertGreaterThan(array_search('.jm-tile', $all, true), array_search('.jm-tally', $all, true));
        static::assertGreaterThan(array_search('.jm-tile--zero .jm-tile__value', $all, true), array_search('.jm-tally__figure--zero .jm-tile__value', $all, true));
    }

    public function testEveryClassOfATallyHasARuleAndEveryRuleOfATallyAClassOfItsTemplate(): void
    {
        $template = (string) file_get_contents(__DIR__ . '/../../templates/dashboard/_tally.html.twig');
        preg_match_all('/jm-tally(?:__[a-z]+)?(?:--[a-z]+)?/', $template, $used);
        $used = array_values(array_unique($used[0]));
        sort($used);

        $styled = [];
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                preg_match_all('/jm-tally(?:__[a-z]+)?(?:--[a-z]+)?/', $selector, $classes);
                array_push($styled, ...$classes[0]);
            }
        }
        $styled = array_values(array_unique($styled));
        sort($styled);

        static::assertSame(['jm-tally', 'jm-tally__figure', 'jm-tally__figure--zero', 'jm-tally__figures', 'jm-tally__head', 'jm-tally__name', 'jm-tally__status', 'jm-tally__value'], $used);
        static::assertSame($used, $styled);
    }

    public function testTheWordAndTheLoneTagOfATallyTakeTheHeightOfAFigure(): void
    {
        $status = self::declarationsOf('.jm .jm-tally__status', null);
        $value = array_column(self::declarationsOf('.jm .jm-tile__value', null), 1, 0);

        static::assertSame([], self::declarationsOf('.jm-tally__status', null), 'it sits on a paragraph: its rules go through .jm');
        static::assertSame([['display', 'flex'], ['align-items', 'center'], ['min-height', '25px'], ['color', 'var(--jm-muted)'], ['font-size', '14px']], $status);
        static::assertSame(25.0, (float) $value['font-size'] * (float) $value['line-height']);
        static::assertSame([['display', 'flex'], ['align-items', 'center'], ['gap', '8px']], self::declarationsOf('.jm-tally__head', null));

        $label = array_column(self::declarationsOf('.jm .jm-tile__label', null), 1, 0);
        static::assertSame([['margin', '-2px 0']], self::declarationsOf('.jm-tally__head .jm-tag', null));
        static::assertLessThanOrEqual((float) $label['font-size'] * (float) $label['line-height'], self::badgeHeight() - 4, 'the tag beside the label, borders included, does not make the tally taller than a tile');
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

    public function testAToneOnlyColoursTheFrameOfATile(): void
    {
        static::assertSame([['min-width', '168px'], ['border-color', 'var(--jm-warn-border)']], self::declarationsOf('.jm-tile--warn', null));
        static::assertSame([['min-width', '168px'], ['border-color', 'var(--jm-bad-border)']], self::declarationsOf('.jm-tile--bad', null));
    }

    public function testATileOrATagThatIsALinkKeepsItsColours(): void
    {
        static::assertContains(['color', 'inherit'], self::declarationsOf('.jm-tile', null));
        static::assertContains(['text-decoration', 'none'], self::declarationsOf('.jm-tile', null));
        static::assertContains(['color', 'inherit'], self::declarationsOf('.jm-tile[href]:hover', null));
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
        static::assertSame([['width', '140px']], self::declarationsOf('.jm-table--legend .jm-bar', null));
        static::assertSame([['white-space', 'normal']], self::declarationsOf('.jm-table.jm-table--legend tbody td.jm-col-problems', null), 'the tags of a route wrap rather than widen the table');
        static::assertContains(['white-space', 'nowrap'], self::declarationsOf('.jm-tag', null), 'a tag never breaks inside itself');
        static::assertSame([['padding-left', '10px']], self::declarationsOf('.jm-table:has(.jm-split) :is(th, td):not(:first-child)', null), 'the tables of Background keep their room');
        static::assertContains(['width', '160px'], self::declarationsOf('.jm-bar', null));
    }

    public function testTheTilesAndTheTableWithTheLegendKeepTheirWidthWithoutHas(): void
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
            static::assertDoesNotMatchRegularExpression('/jm-tiles?\b|jm-tile_|jm-tile-|jm-legend|jm-table--legend|jm-table-wrap/', $selector, 'a browser without :has() would let the page or the table grow');
        }
    }

    public function testEveryClassOfTheComponentTilesHasARuleAndEveryRuleAClassOfTheirTemplate(): void
    {
        $template = (string) file_get_contents(__DIR__ . '/../../templates/dashboard/block/component_tiles.html.twig');
        preg_match_all('/jm-ctiles?(?:__[a-z]+)?(?:--[a-z]+)?/', $template, $used);
        $used = array_values(array_unique($used[0]));
        sort($used);

        $styled = [];
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (preg_match_all('/jm-ctiles?(?:__[a-z]+)?(?:--[a-z]+)?/', $selector, $classes) > 0) {
                    static::assertNull($rule['at'], $selector);
                    static::assertStringNotContainsString(':has(', $selector, 'a browser without :has() would let the page grow');
                    static::assertNotSame([], $rule['declarations'], $selector);
                    array_push($styled, ...$classes[0]);
                }
            }
        }
        $styled = array_values(array_unique($styled));
        sort($styled);

        static::assertSame(
            ['jm-ctile', 'jm-ctile__body', 'jm-ctile__dot', 'jm-ctile__figure', 'jm-ctile__figure--reading', 'jm-ctile__figure--zero', 'jm-ctile__figures', 'jm-ctile__head', 'jm-ctile__label', 'jm-ctile__line', 'jm-ctile__name', 'jm-ctile__reading', 'jm-ctile__title', 'jm-ctile__value', 'jm-ctile__version', 'jm-ctiles', 'jm-ctiles__absent', 'jm-ctiles__foot', 'jm-ctiles__label', 'jm-ctiles__more', 'jm-ctiles__row'],
            $used,
        );
        static::assertSame([], array_values(array_diff($styled, $used)), 'no rule styles a class the template does not write');
        static::assertSame(
            ['jm-ctile__body', 'jm-ctile__figure', 'jm-ctile__figure--reading', 'jm-ctile__head', 'jm-ctile__line', 'jm-ctile__title'],
            array_values(array_diff($used, $styled)),
            'what the classes of a card already style, named for the tests and the end-to-end scripts',
        );

        preg_match_all('/class="([^"{]*)/', $template, $written);
        foreach (array_unique(preg_split('/\s+/', implode(' ', $written[1]), -1, \PREG_SPLIT_NO_EMPTY) ?: []) as $class) {
            static::assertMatchesRegularExpression('/^jm-(?:ctiles?(?:__[a-z]+)?|card|card__(?:head|title|mention|body|setting|label|data|dot|dot--|message|message--)|visually-hidden)$/', $class, 'every other class of the template is one the cards of the Overview already style');
        }
        foreach (['ok', 'bad', 'warn', 'unknown'] as $tone) {
            static::assertNotSame([], self::declarationsOf('.jm-card__dot--' . $tone, null), $tone);
        }
        foreach (['bad', 'warn', 'unknown'] as $tone) {
            static::assertNotSame([], self::declarationsOf('.jm-card__message--' . $tone, null), $tone);
        }
    }

    public function testTheComponentCardsShareTheWidthOfAGridAndLeadToTheirDetailAsAWhole(): void
    {
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['gap', '14px'], ['margin-bottom', '20px']], self::declarationsOf('.jm-ctiles', null));
        static::assertSame([['display', 'grid'], ['grid-template-columns', 'repeat(auto-fill, minmax(min(100%, 280px), 1fr))'], ['gap', '20px']], self::declarationsOf('.jm-ctiles__row', null), 'cards of one width, never wider than the page');
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['color', 'inherit'], ['text-decoration', 'none']], self::declarationsOf('.jm .jm-ctile', null));
        static::assertSame([], self::declarationsOf('.jm-ctile', null), 'it sits on a link: its rules go through .jm');
        static::assertSame([['border-color', 'var(--jm-muted)'], ['color', 'inherit'], ['text-decoration', 'none']], self::declarationsOf('.jm a.jm-ctile:hover', null));
        static::assertSame([['text-decoration', 'underline']], self::declarationsOf('.jm a.jm-ctile:hover .jm-ctile__name', null));
        static::assertSame([['border-radius', 'var(--jm-radius-sm)']], self::declarationsOf('.jm .jm-ctile:focus-visible', null), 'the focus ring keeps the corners of the card');
        static::assertContains(['border-radius', 'var(--jm-radius-sm)'], self::declarationsOf('.jm-card', null));

        $all = self::selectorsIn(self::rules(), null);
        static::assertGreaterThan(array_search('.jm :focus-visible', $all, true), array_search('.jm .jm-ctile:focus-visible', $all, true));
    }

    public function testALongNameVersionValueOrSentenceOfAComponentCardBreaksInsteadOfWideningThePage(): void
    {
        foreach (['.jm .jm-card__title', '.jm .jm-card__mention', '.jm-card__label, .jm-card__data', '.jm-card__message'] as $selector) {
            $declarations = [];
            foreach (explode(', ', $selector) as $one) {
                $declarations = [...$declarations, ...self::declarationsOf($one, null)];
            }
            static::assertContains(['overflow-wrap', 'anywhere'], $declarations, $selector);
        }
        static::assertSame([['display', 'inline-flex'], ['margin', '0 10px 1px 0'], ['vertical-align', 'middle']], self::declarationsOf('.jm .jm-ctile__dot', null), 'the dot stays on the line of the name');
        static::assertSame([['flex', '0 1 auto'], ['text-align', 'right']], self::declarationsOf('.jm .jm-ctile__version', null));
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['margin', '0']], self::declarationsOf('.jm .jm-ctile__figures', null));
        static::assertSame([['margin', '0 0 0 auto'], ['font-variant-numeric', 'tabular-nums'], ['text-align', 'right']], self::declarationsOf('.jm .jm-ctile__value', null));
        static::assertSame([['color', 'var(--jm-muted)'], ['font-weight', '400']], self::declarationsOf('.jm .jm-ctile__label', null), 'a host that sets its terms in bold keeps them plain');
    }

    public function testAMutedFigureAndTheWordReadingOfAComponentCardAreInTheMutedColourAtTheHeightOfAFigure(): void
    {
        static::assertSame([['color', 'var(--jm-muted)']], self::declarationsOf('.jm-ctile__figure--zero .jm-ctile__value', null));

        $reading = array_column(self::declarationsOf('.jm .jm-ctile__reading', null), 1, 0);
        $figure = array_column(self::declarationsOf('.jm-card__setting', null), 1, 0);

        static::assertSame([], self::declarationsOf('.jm-ctile__reading', null), 'it sits on a paragraph: its rules go through .jm');
        static::assertSame('var(--jm-muted)', $reading['color']);
        static::assertSame([$figure['font-size'], $figure['line-height']], [$reading['font-size'], $reading['line-height']]);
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
        static::assertStringContainsString('<p class="jm-node" data-jm-node="{{ page.tabs.node }}" data-jm-node-changed hidden>', (string) file_get_contents(__DIR__ . '/../../templates/dashboard/_screen.html.twig'));
    }

    public function testTheUnknownToneHasItsOwnFrameAndAWordReadableOnItsTagInBothThemes(): void
    {
        static::assertSame([['border-color', 'var(--jm-unknown-border)']], self::declarationsOf('.jm-tile--unknown', null));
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

    public function testTheFootOfTheComponentTilesWrapsAndBreaksALongNameOrSentence(): void
    {
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['gap', '4px 16px'], ['color', 'var(--jm-faint)'], ['font-size', '13px']], self::declarationsOf('.jm .jm-ctiles__foot', null));
        static::assertSame([], self::declarationsOf('.jm-ctiles__foot', null), 'it sits on a paragraph: its rules go through .jm');
        static::assertSame([['color', 'var(--jm-muted)'], ['min-width', '0'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-ctiles__more', null));
        static::assertSame([['color', 'var(--jm-muted)'], ['font-weight', '600']], self::declarationsOf('.jm-ctiles__label', null));
        static::assertSame([['min-width', '0'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-ctiles__absent', null));
    }

    /**
     * @return iterable<string, array{string, string, list<string>, list<string>}>
     */
    public static function blocksOfADetail(): iterable
    {
        yield 'head' => ['component_head', '/jm-chead(?:__[a-z]+)?(?:--[a-z]+)?/', ['jm-chead', 'jm-chead--bare', 'jm-chead__line', 'jm-chead__name', 'jm-chead__note', 'jm-chead__reading', 'jm-chead__version'], []];
        yield 'checks' => ['component_checks', '/jm-cchecks?(?:__[a-z]+)?(?:--[a-z]+)?/', ['jm-ccheck', 'jm-ccheck__age', 'jm-ccheck__body', 'jm-ccheck__cause', 'jm-ccheck__head', 'jm-ccheck__id', 'jm-ccheck__text', 'jm-ccheck__title', 'jm-cchecks', 'jm-cchecks__card', 'jm-cchecks__head'], ['jm-ccheck--bad', 'jm-ccheck--warn']];
        yield 'boxes' => [
            'figure_boxes',
            '/jm-fbox(?:es)?(?:__[a-z]+)?(?:--[a-z]+)?/',
            ['jm-fbox', 'jm-fbox--names', 'jm-fbox__bar', 'jm-fbox__data', 'jm-fbox__figure', 'jm-fbox__figure--share', 'jm-fbox__figure--zero', 'jm-fbox__figures', 'jm-fbox__fill', 'jm-fbox__head', 'jm-fbox__label', 'jm-fbox__label--setting', 'jm-fbox__line', 'jm-fbox__name', 'jm-fbox__names', 'jm-fbox__reading', 'jm-fbox__title', 'jm-fbox__track', 'jm-fbox__value', 'jm-fboxes', 'jm-fboxes__row', 'jm-fboxes__row--names'],
            ['jm-fbox__figure--bad', 'jm-fbox__figure--warn'],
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
        foreach (['bad', 'warn'] as $tone) {
            static::assertContains(['border-color', 'var(--jm-' . $tone . '-border)'], self::declarationsOf('.jm-tile--' . $tone, null), 'the frame of a card or of a box');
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

    public function testTheBoxesWrapEachAtTheWidthOfItsContentAndGiveWayBeforeThePageGrows(): void
    {
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['gap', '12px'], ['margin-bottom', '16px']], self::declarationsOf('.jm-fboxes', null));
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['gap', '12px']], self::declarationsOf('.jm-fboxes__row', null), 'no alignment is set: the boxes of figures of a row share its height');
        static::assertSame([['align-items', 'flex-start']], self::declarationsOf('.jm-fboxes__row--names', null), 'a short list of names keeps its own height beside a long one');
        static::assertSame([['flex', '0 1 auto'], ['flex-direction', 'column'], ['align-items', 'stretch'], ['gap', '8px'], ['min-width', '0']], self::declarationsOf('.jm .jm-fbox', null));
        static::assertSame([], self::declarationsOf('.jm-fbox', null), 'a rule of the tile it also is must not win over its own');
        static::assertSame([['max-width', '560px']], self::declarationsOf('.jm .jm-fbox--names', null));
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['align-items', 'center'], ['gap', '2px 8px']], self::declarationsOf('.jm-fbox__head', null));
        static::assertSame(
            [['min-width', '0'], ['color', 'var(--jm-text-strong)'], ['font-size', '13px'], ['font-weight', '600'], ['overflow-wrap', 'anywhere']],
            self::declarationsOf('.jm .jm-fbox__title', null),
        );
        static::assertSame([], self::declarationsOf('.jm-fbox__title', null), 'it sits on a heading: its rules go through .jm');
        static::assertSame([['flex', 'none']], self::declarationsOf('.jm-fbox .jm-tag', null));
    }

    public function testAFigureOfABoxStacksItsLabelOverItsValueAndBreaksALongOne(): void
    {
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['gap', '8px 28px'], ['margin', '0']], self::declarationsOf('.jm-fbox__figures', null));
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['gap', '2px'], ['min-width', '0']], self::declarationsOf('.jm-fbox__figure', null));
        static::assertSame([['color', 'var(--jm-muted)'], ['font-size', '12px'], ['font-weight', '400'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-fbox__label', null), 'no forced capitals');
        static::assertSame([['font-family', 'var(--jm-font-mono)']], self::declarationsOf('.jm-fbox__label--setting', null));
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['gap', '4px'], ['min-width', '0'], ['margin', '0']], self::declarationsOf('.jm-fbox__data', null));
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['align-items', 'center'], ['gap', '2px 8px'], ['min-width', '0']], self::declarationsOf('.jm-fbox__line', null));
        static::assertSame(
            [['min-width', '0'], ['color', 'var(--jm-text-strong)'], ['font-size', '16px'], ['font-weight', '600'], ['font-variant-numeric', 'tabular-nums'], ['overflow-wrap', 'anywhere']],
            self::declarationsOf('.jm-fbox__value', null),
        );
        static::assertSame([['color', 'var(--jm-muted)']], self::declarationsOf('.jm-fbox__figure--zero .jm-fbox__value', null));
        static::assertSame(
            [['display', 'flex'], ['flex-wrap', 'wrap'], ['gap', '2px 14px'], ['margin', '0'], ['padding', '0'], ['font-size', '13px'], ['list-style', 'none']],
            self::declarationsOf('.jm-fbox__names', null),
        );
        static::assertSame([['min-width', '0'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-fbox__name', null));
    }

    public function testTheBarOfAShareIsThinAsWideAsItsFigureAndTakesTheToneOfItsMark(): void
    {
        static::assertSame([['min-width', '112px']], self::declarationsOf('.jm-fbox__figure--share', null));
        static::assertSame([['display', 'block'], ['width', '100%'], ['height', '4px'], ['border-radius', '2px']], self::declarationsOf('.jm-fbox__bar', null));
        static::assertSame([['fill', 'var(--jm-surface-strong)']], self::declarationsOf('.jm-fbox__track', null));
        static::assertSame([['fill', 'var(--jm-primary-light)']], self::declarationsOf('.jm-fbox__fill', null));
        static::assertSame([['fill', 'var(--jm-warn)']], self::declarationsOf('.jm-fbox__figure--warn .jm-fbox__fill', null));
        static::assertSame([['fill', 'var(--jm-bad-strong)']], self::declarationsOf('.jm-fbox__figure--bad .jm-fbox__fill', null));
        static::assertSame([], array_values(array_filter(self::selectorsIn(self::rules(), null), static fn(string $selector): bool => str_contains($selector, 'jm-fbox__figure--info'))), 'an Info mark keeps the colour of a plain bar');

        $forced = '@media (forced-colors: active)';
        static::assertSame([['height', '6px'], ['border', '1px solid CanvasText'], ['forced-color-adjust', 'none']], self::declarationsOf('.jm-fbox__bar', $forced));
        static::assertSame([['fill', 'Canvas']], self::declarationsOf('.jm-fbox .jm-fbox__track', $forced));
        static::assertSame([['fill', 'Highlight']], self::declarationsOf('.jm-fbox .jm-fbox__fill', $forced), 'as specific as the fill of a tone, and written after it');
    }

    public function testABoxBeingReadTakesTheHeightOfABoxOfFiguresAndItsWordIsMuted(): void
    {
        static::assertSame(
            [['display', 'flex'], ['flex', '1 0 auto'], ['align-items', 'center'], ['min-height', '71.5px'], ['color', 'var(--jm-muted)'], ['font-size', '14px']],
            self::declarationsOf('.jm .jm-fbox__reading', null),
        );
        static::assertSame([], self::declarationsOf('.jm-fbox__reading', null), 'it sits on a paragraph: its rules go through .jm');

        $lineHeight = (float) array_column(self::declarationsOf('.jm', null), 1, 0)['line-height'];
        $size = static fn(string $selector): float => (float) array_column(self::declarationsOf($selector, null), 1, 0)['font-size'];
        $gap = static fn(string $selector): float => (float) array_column(self::declarationsOf($selector, null), 1, 0)['gap'];
        static::assertSame(
            71.5,
            $size('.jm .jm-fbox__title') * $lineHeight + $gap('.jm .jm-fbox') + $size('.jm-fbox__label') * $lineHeight + $gap('.jm-fbox__figure') + $size('.jm-fbox__value') * $lineHeight,
            'a title, a label and a value',
        );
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

    public function testEveryClassOfTheCardsAndOfTheWebServerHasARuleAndEveryRuleAClassOfTheirTemplates(): void
    {
        $pattern = '/jm-(?:card|columns|server)(?:__[a-z]+)?(?:--[a-z]+)?/';
        $template = '';
        foreach (['_card', '_dot', 'block/cards', 'block/server'] as $name) {
            $template .= (string) file_get_contents(__DIR__ . '/../../templates/dashboard/' . $name . '.html.twig');
        }
        preg_match_all($pattern, $template, $used);
        $used = array_values(array_unique($used[0]));
        sort($used);

        $styled = [];
        foreach ([...self::rules(), ...self::rules('jmonitor-easyadmin.css')] as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (preg_match_all($pattern, $selector, $classes) > 0) {
                    static::assertContains($rule['at'], [null, '@media (forced-colors: active)', '@container jm-columns (width >= 760px)', '@container jm-stack (width < 820px)'], $selector);
                    static::assertStringNotContainsString(':has(', $selector, 'a browser without :has() would let the page grow');
                    static::assertNotSame([], $rule['declarations'], $selector);
                    array_push($styled, ...$classes[0]);
                }
            }
        }
        $styled = array_values(array_unique($styled));
        sort($styled);

        $written = ['jm-card', 'jm-card__body', 'jm-card__data', 'jm-card__detail', 'jm-card__dot', 'jm-card__head', 'jm-card__item', 'jm-card__label', 'jm-card__line', 'jm-card__list', 'jm-card__mark', 'jm-card__mention', 'jm-card__more', 'jm-card__name', 'jm-card__reading', 'jm-card__row', 'jm-card__row--absent', 'jm-card__setting', 'jm-card__title', 'jm-card__value', 'jm-columns', 'jm-columns__col', 'jm-columns__grid', 'jm-server', 'jm-server__tag'];
        $toned = ['jm-card--settings', 'jm-card--versions', 'jm-card__dot--bad', 'jm-card__dot--info', 'jm-card__dot--off', 'jm-card__dot--ok', 'jm-card__dot--unknown', 'jm-card__dot--warn'];
        $ofComponentCards = ['jm-card__message', 'jm-card__message--bad', 'jm-card__message--unknown', 'jm-card__message--warn'];
        $expected = [...$written, ...$toned, ...$ofComponentCards];
        sort($expected);

        static::assertSame($written, $used);
        static::assertSame($expected, $styled);
        static::assertStringContainsString("' jm-card--' ~ card.shape", $template);
        static::assertStringContainsString('jm-card__dot--{{ tone }}', $template);
        static::assertStringContainsString('jm-tag--{{ row.mark.tone }}', $template);
        foreach (['ok', 'warn', 'bad', 'unknown', 'info'] as $tone) {
            static::assertNotSame([], self::declarationsOf('.jm-tag--' . $tone, null), 'the mark of a setting, ' . $tone);
        }

        preg_match_all('/class="([^"{]*)/', $template, $classes);
        foreach (array_unique(preg_split('/\s+/', implode(' ', $classes[1]), -1, \PREG_SPLIT_NO_EMPTY) ?: []) as $class) {
            static::assertMatchesRegularExpression('/^jm-(?:card(?:__[a-z]+)?(?:--[a-z]*)?|columns(?:__[a-z]+)?|server(?:__[a-z]+)?|visually-hidden|tag(?:--)?)$/', $class, 'every other class of the templates is one the bundle already styles');
        }
        static::assertStringNotContainsString(' style=', $template);
    }

    public function testTheCardsStandInOneColumnUnlessTheirBlockIsWideEnoughForTwo(): void
    {
        $wide = '@container jm-columns (width >= 760px)';

        static::assertSame([['container-type', 'inline-size'], ['container-name', 'jm-columns'], ['margin-bottom', '20px']], self::declarationsOf('.jm-columns', null));
        static::assertSame([['display', 'grid'], ['grid-template-columns', 'minmax(0, 1fr)'], ['align-items', 'start'], ['gap', '20px'], ['min-width', '0']], self::declarationsOf('.jm-columns__grid', null));
        static::assertSame(self::declarationsOf('.jm-columns__grid', null), self::declarationsOf('.jm-columns__col', null));
        static::assertSame([['grid-template-columns', 'minmax(0, 560px) minmax(0, 368px)'], ['justify-content', 'start']], self::declarationsOf('.jm-columns__grid', $wide));
        static::assertSame(['.jm-columns__grid', '.jm-columns__col:only-child', '.jm-screen--wide .jm-columns__grid', '.jm-screen--wide .jm-columns__col:only-child'], self::selectorsIn(self::rules(), $wide));
        static::assertSame([['max-width', '368px']], self::declarationsOf('.jm-columns__col:only-child', $wide), 'the side column alone keeps its width');
        foreach (self::rules() as $rule) {
            if ($rule['at'] !== null && str_starts_with($rule['at'], '@media ')) {
                foreach ($rule['selectors'] as $selector) {
                    static::assertDoesNotMatchRegularExpression('/\.jm-columns/', $selector, 'laid out by its own width, not by the window');
                }
            }
        }
    }

    public function testTheCardsOfTheScreensWrapOnThirdsOfTheGapTheColumnsUnderThemShare(): void
    {
        $gap = 'var(--jm-grid-gap)';
        $third = 'calc((100% - 2 * var(--jm-grid-gap)) / 3';
        $twoThirds = 'calc((100% - 2 * var(--jm-grid-gap)) * 2 / 3 + var(--jm-grid-gap)';

        static::assertContains(['--jm-grid-gap', '16px'], self::declarationsOf('.jm', null));
        static::assertSame([['container-type', 'inline-size'], ['container-name', 'jm-digests'], ['display', 'flex'], ['flex-wrap', 'wrap'], ['align-items', 'stretch'], ['gap', $gap], ['margin-bottom', $gap]], self::declarationsOf('.jm-digests', null));
        static::assertSame([['flex-basis', '100%']], self::declarationsOf('.jm-digests > .jm-digest', '@container jm-digests (width < 820px)'), 'one column as soon as three cards do not fit in a row');
        static::assertContains(['flex', '1 1 ' . $third . ' - 1px)'], self::declarationsOf('.jm-digest', null), 'a third, a pixel short so that a rounded width never sends the third card to the next row');
        static::assertContains(['flex-basis', 'calc(50% - var(--jm-grid-gap) / 2 - 1px)'], self::declarationsOf('.jm-digest--requests', null));
        static::assertSame(self::declarationsOf('.jm-digest--requests', null), self::declarationsOf('.jm-digest--queries', null));
        static::assertContains(['flex-basis', $twoThirds . ' - 1px)'], self::declarationsOf('.jm-digest--background', null));
        foreach (['.jm-digest', '.jm-digest--requests', '.jm-digest--background'] as $card) {
            $width = array_column(self::declarationsOf($card, null), 1, 0)['min-width'];
            static::assertMatchesRegularExpression('/^min\(100%, [1-9][0-9]*px\)$/', $width, $card . ' never asks for more than its row on a narrow screen');
        }

        $wide = '@container jm-columns (width >= 760px)';
        static::assertSame([['max-width', 'none']], self::declarationsOf('.jm-screen--wide', null), 'the page of the cards takes the width of the page');
        static::assertSame([['grid-template-columns', $twoThirds . ') minmax(0, 1fr)']], self::declarationsOf('.jm-screen--wide .jm-columns__grid', $wide), 'the columns stand under two thirds and one third of the cards');
        static::assertSame([['grid-column', '1 / -1'], ['grid-template-columns', 'repeat(3, minmax(0, 1fr))'], ['max-width', 'none']], self::declarationsOf('.jm-screen--wide .jm-columns__col:only-child', $wide), 'cards without a main column stand side by side, on the thirds of the cards above');
        static::assertSame([['gap', $gap]], self::declarationsOf('.jm-screen--wide .jm-columns__grid', null));
        static::assertSame([['gap', $gap]], self::declarationsOf('.jm-screen--wide .jm-columns__col', null));
        static::assertContains(['--jm-grid-gap', 'var(--ea-sp-10)'], array_merge(...array_column(array_filter(self::rules('jmonitor-easyadmin.css'), static fn(array $rule): bool => $rule['selectors'] === ['.jm.jm--easyadmin[data-jm-theme]']), 'declarations')));

        foreach ([...self::rules(), ...self::rules('jmonitor-easyadmin.css')] as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, 'jm-digest') || str_contains($selector, 'jm-screen--wide')) {
                    static::assertStringNotContainsString(':has(', $selector);
                    static::assertFalse($rule['at'] !== null && str_starts_with($rule['at'], '@media (m'), $selector . ' is laid out by the room it has, not by the window');
                }
            }
        }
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

        $toned = ['jm-pill--bad', 'jm-pill--warn', 'jm-pill__dot', 'jm-srv__fill--bad', 'jm-srv__fill--info', 'jm-srv__fill--warn'];
        $expected = array_values(array_unique([...$used, ...$toned]));
        sort($expected);

        static::assertSame($expected, $styled);
        static::assertStringContainsString('jm-pill jm-pill--{{ pill.tone }}', $template);
        static::assertStringContainsString('jm-srv__fill--{{ gauge.tone }}', $template);
        static::assertStringContainsString("class: 'jm-pill__dot'", $template);
        static::assertStringNotContainsString(' style=', $template);
        static::assertSame([['container-type', 'inline-size'], ['container-name', 'jm-stack']], \array_slice(self::declarationsOf('.jm-stack', null), 0, 2));
        static::assertSame([['flex-basis', '100%']], self::declarationsOf('.jm-stack > .jm-card', '@container jm-stack (width < 820px)'), 'one column where two cards do not fit in a row');
    }

    public function testAVersionSendsItsMarkToTheNextLineRatherThanBreakItsName(): void
    {
        static::assertSame([['flex-wrap', 'wrap'], ['row-gap', '2px']], self::declarationsOf('.jm-card--versions .jm-card__setting', null));
        static::assertContains(['margin-left', 'auto'], self::declarationsOf('.jm-card--versions .jm-card__mark', null));
    }

    public function testTheHeadOfACardOfAScreenIsOneRowWithAButtonAsLargeAsAFinger(): void
    {
        static::assertSame([['flex-wrap', 'nowrap'], ['gap', '8px'], ['min-height', '44px'], ['padding', '0 4px 0 16px']], self::declarationsOf('.jm .jm-digest__head', null), 'written under .jm, or the head of a card wins');
        static::assertSame([['flex', '1 1 auto']], self::declarationsOf('.jm .jm-digest__head .jm-card__title', null));
        $open = array_column(self::declarationsOf('.jm .jm-digest__open', null), 1, 0);
        static::assertSame(['44px', '44px', 'none', 'var(--jm-muted)'], [$open['width'], $open['height'], $open['flex'], $open['color']]);
        static::assertSame([['padding', '0 var(--ea-sp-2) 0 var(--ea-sp-8)']], array_merge(...array_column(array_filter(self::rules('jmonitor-easyadmin.css'), static fn(array $rule): bool => $rule['selectors'] === ['.jm--easyadmin .jm-srv .jm-digest__head', '.jm--easyadmin .jm-digest .jm-digest__head']), 'declarations')));
    }

    public function testAGroupOfFiguresIsSeparatedByALineThatALeadingGroupOfARowHides(): void
    {
        static::assertSame([['padding', '14px 16px'], ['overflow', 'hidden']], self::declarationsOf('.jm-digest__figures', null));
        static::assertSame([['display', 'flex'], ['flex-wrap', 'wrap'], ['gap', '12px 0'], ['margin-left', '-25px']], self::declarationsOf('.jm-digest__groups', null), 'the line and the room of the first group of a row stand out of the card');
        $group = array_column(self::declarationsOf('.jm-digest__group', null), 1, 0);
        static::assertSame(['24px', '1px solid var(--jm-border)', 'wrap'], [$group['padding-left'], $group['border-left'], $group['flex-wrap']]);
        static::assertSame([['padding-right', '24px']], self::declarationsOf('.jm-digest__group:not(:last-child)', null));
    }

    public function testAFigureOfACardTellsItsToneAndItsZeroInTheColoursOfTheTiles(): void
    {
        static::assertContains(['font-size', '22px'], self::declarationsOf('.jm .jm-digest__value', null));
        static::assertSame([['color', 'var(--jm-muted)']], self::declarationsOf('.jm .jm-digest__value--zero', null));
        static::assertSame([['color', 'var(--jm-warn)']], self::declarationsOf('.jm .jm-digest__value--warn', null));
        static::assertSame([['color', 'var(--jm-bad)']], self::declarationsOf('.jm .jm-digest__value--bad', null));
        static::assertSame([['fill', 'var(--jm-ok)']], self::declarationsOf('.jm-digest__fill', null));

        $forced = '@media (forced-colors: active)';
        static::assertSame([['border', '1px solid CanvasText'], ['forced-color-adjust', 'none']], self::declarationsOf('.jm-digest__bar', $forced));
        static::assertSame([['fill', 'Highlight']], self::declarationsOf('.jm-digest__fill', $forced));
    }

    public function testALineOfACardCutsItsNameAndKeepsItsTagOrItsValueWhole(): void
    {
        $name = array_column(self::declarationsOf('.jm-digest__name', null), 1, 0);
        static::assertSame(['1 1 0', '0', 'hidden', 'ellipsis', 'nowrap'], [$name['flex'], $name['min-width'], $name['overflow'], $name['text-overflow'], $name['white-space']]);
        static::assertSame([['flex', 'none']], self::declarationsOf('.jm-digest__line > .jm-tag', null));
        static::assertContains(['white-space', 'nowrap'], self::declarationsOf('.jm-digest__fact', null));
        static::assertSame([['margin', '0'], ['padding', '0'], ['list-style', 'none']], self::declarationsOf('.jm .jm-digest__lines', null));
    }

    public function testACardHasOneFrameAndAHeadOnALightBackgroundWithItsTitleInTheNormalWeight(): void
    {
        static::assertSame([['min-width', '0'], ['border', '1px solid var(--jm-border)'], ['border-radius', 'var(--jm-radius-sm)'], ['background', 'var(--jm-card-bg)'], ['overflow', 'clip']], self::declarationsOf('.jm-card', null));
        static::assertSame(
            [['display', 'flex'], ['flex-wrap', 'wrap'], ['align-items', 'center'], ['gap', '0 8px'], ['padding', '10px 16px'], ['border-bottom', '1px solid var(--jm-border)'], ['background', 'var(--jm-card-head-bg)']],
            self::declarationsOf('.jm-card__head', null),
        );
        static::assertSame(
            [['min-width', '0'], ['margin', '0'], ['color', 'var(--jm-text)'], ['font-size', '14px'], ['font-weight', '400'], ['line-height', '20px'], ['overflow-wrap', 'anywhere']],
            self::declarationsOf('.jm .jm-card__title', null),
        );
        static::assertSame([], self::declarationsOf('.jm-card__title', null), 'it sits on a heading: its rules go through .jm');
        static::assertSame(
            [['min-width', '0'], ['margin-left', 'auto'], ['color', 'var(--jm-muted)'], ['font-size', '12px'], ['line-height', '20px'], ['overflow-wrap', 'anywhere']],
            self::declarationsOf('.jm .jm-card__mention', null),
        );
        static::assertSame([], self::declarationsOf('.jm-card__mention', null), 'it may sit on a code: the size of .jm code would win');
        static::assertContains(['font-family', 'var(--jm-font-mono)'], self::declarationsOf('.jm code', null));
        static::assertSame([['display', 'flex'], ['flex-direction', 'column'], ['gap', '8px'], ['padding', '12px 16px']], self::declarationsOf('.jm-card__body', null));
        static::assertSame([['margin', '0']], self::declarationsOf('.jm-card__body > .jm-notice', null));
        static::assertSame([['margin', '0'], ['padding', '0'], ['list-style', 'none']], self::declarationsOf('.jm .jm-card__list', null));
        static::assertSame([['margin', '0'], ['color', 'var(--jm-muted)'], ['font-size', '13px'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm .jm-card__more', null));
        static::assertSame([], self::declarationsOf('.jm-card__more', null), 'it sits on a paragraph: its rules go through .jm');
    }

    public function testTheRowsOfACardAreTightAndSeparatedByALightLineInsideTheCard(): void
    {
        static::assertSame([['border-top', '1px solid var(--jm-border-subtle)']], self::declarationsOf('.jm-card__item + .jm-card__item', null));
        static::assertSame(
            [['display', 'grid'], ['grid-template-columns', '14px minmax(50%, 1fr) auto'], ['column-gap', '12px'], ['padding', '5px 0'], ['color', 'var(--jm-text)'], ['font-size', '14px'], ['line-height', '20px'], ['text-decoration', 'none']],
            self::declarationsOf('.jm .jm-card__row', null),
        );
        static::assertSame([], self::declarationsOf('.jm-card__row', null), 'it may sit on a link: its rules go through .jm');
        static::assertSame([['text-decoration', 'underline']], self::declarationsOf('.jm a.jm-card__row:hover .jm-card__name', null));
        static::assertSame([['display', 'flex'], ['align-items', 'center'], ['gap', '10px'], ['padding', '4px 0'], ['font-size', '14px'], ['line-height', '20px']], self::declarationsOf('.jm-card__setting', null), 'a setting has no line');
        foreach (self::rules() as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, 'jm-card__setting')) {
                    static::assertSame([], array_filter($rule['declarations'], static fn(array $declaration): bool => str_starts_with($declaration[0], 'border')), $selector);
                }
            }
        }
    }

    public function testTheDotTheValueAndTheNameOfARowShareItsFirstLineAndReadingTakesTheWidthUnderThem(): void
    {
        static::assertSame([['grid-area', '1 / 1'], ['display', 'flex'], ['width', '14px'], ['height', '14px'], ['margin', '3px 0 0']], self::declarationsOf('.jm-card__dot', null), 'an icon centred on the first line of 20 px');
        static::assertSame([['grid-area', '1 / 2'], ['display', 'flex'], ['align-items', 'baseline'], ['gap', '8px'], ['min-width', '0']], self::declarationsOf('.jm-card__line', null));
        static::assertSame([['grid-area', '1 / 3'], ['min-width', '0'], ['color', 'var(--jm-muted)'], ['font-size', '13px'], ['font-variant-numeric', 'tabular-nums'], ['text-align', 'right'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-card__value', null));
        static::assertSame([['grid-area', '2 / 2 / auto / -1'], ['color', 'var(--jm-muted)'], ['font-size', '13px'], ['line-height', '18px']], self::declarationsOf('.jm-card__reading', null));
    }

    public function testALongNameDetailValueOrMessageOfACardBreaksOrIsCutInsteadOfWideningThePage(): void
    {
        static::assertSame([['flex', '0 1 auto'], ['min-width', '0'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-card__name', null));
        static::assertSame(
            [['flex', '1 1 0'], ['min-width', '0'], ['overflow', 'hidden'], ['color', 'var(--jm-muted)'], ['font-size', '13px'], ['text-overflow', 'ellipsis'], ['white-space', 'nowrap']],
            self::declarationsOf('.jm-card__detail', null),
        );
        static::assertSame([['min-width', '0'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-card__label', null));
        static::assertSame([['min-width', '0'], ['overflow-wrap', 'anywhere']], self::declarationsOf('.jm-card__data', null));
        static::assertContains(['overflow-wrap', 'anywhere'], self::declarationsOf('.jm-server__tag', null));
    }

    public function testEachToneHasTheColourOfItsIconAndOfItsMessage(): void
    {
        foreach (['ok' => 'var(--jm-ok)', 'warn' => 'var(--jm-warn)', 'bad' => 'var(--jm-bad-strong)', 'unknown' => 'var(--jm-muted)', 'info' => 'var(--jm-muted)', 'off' => 'var(--jm-muted)'] as $tone => $colour) {
            static::assertSame([['color', $colour]], self::declarationsOf('.jm-card__dot--' . $tone, null), $tone);
        }
        static::assertSame('var(--jm-warn)', self::theme(self::DARK)['--jm-card-dot-warn'] ?? null);
        static::assertSame('var(--jm-bad-strong)', self::theme(self::DARK)['--jm-card-dot-bad'] ?? null);
        foreach (['warn' => 'var(--jm-warn)', 'bad' => 'var(--jm-bad-strong)', 'unknown' => 'var(--jm-muted)'] as $tone => $colour) {
            static::assertSame([['color', $colour]], self::declarationsOf('.jm-card__message--' . $tone, null), $tone);
        }
        static::assertSame([], self::declarationsOf('.jm-card__message--ok', null));
        static::assertContains(['color', 'CanvasText'], self::declarationsOf('.jm-card__dot', '@media (forced-colors: active)'));
        static::assertContains(['forced-color-adjust', 'none'], self::declarationsOf('.jm-card__dot', '@media (forced-colors: active)'));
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
            $card = self::over(self::colour($theme['--jm-card-bg'] ?? ''), self::colour($theme['--jm-bg'] ?? ''));
            $head = self::over(self::colour($theme['--jm-card-head-bg'] ?? ''), $card);

            foreach (['--jm-text', '--jm-muted', '--jm-warn', '--jm-bad-strong'] as $name) {
                static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme[$name] ?? ''), $card), $name . ', ' . implode(', ', $selectors));
            }
            foreach (['--jm-text', '--jm-muted'] as $name) {
                static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme[$name] ?? ''), $head), $name . ' on the head, ' . implode(', ', $selectors));
            }
            foreach (['--jm-ok', '--jm-warn', '--jm-bad-strong', '--jm-muted'] as $name) {
                static::assertGreaterThanOrEqual(3.0, self::contrast(self::colour($theme[$name] ?? ''), $card), 'a dot, ' . $name . ', ' . implode(', ', $selectors));
            }
            static::assertNotSame(self::colour($theme['--jm-card-bg'] ?? ''), self::colour($theme['--jm-card-head-bg'] ?? ''), 'the head stands on its own background');
        }
    }

    public function testASettingShowsItsLabelInGreyAndAVersionItsValueInBoldBeforeItsMarkAtTheRight(): void
    {
        static::assertSame([['color', 'var(--jm-muted)']], self::declarationsOf('.jm-card--settings .jm-card__label', null));
        static::assertSame([['margin-left', 'auto'], ['text-align', 'right']], self::declarationsOf('.jm-card--settings .jm-card__data', null));
        static::assertSame([['font-weight', '500'], ['font-variant-numeric', 'tabular-nums']], self::declarationsOf('.jm-card--versions .jm-card__data', null));
        static::assertSame([['margin-left', 'auto']], self::declarationsOf('.jm-card--versions .jm-card__mark', null));
        static::assertSame([['flex', 'none']], self::declarationsOf('.jm .jm-card__mark', null));
        static::assertSame([], self::declarationsOf('.jm-card__mark', null), 'it may sit on a link: its rules go through .jm');
        static::assertSame([['border-color', 'var(--jm-ok-border)'], ['background', 'var(--jm-ok-bg)'], ['color', 'var(--jm-ok-text)']], self::declarationsOf('.jm-tag--ok', null));
        static::assertSame(self::declarationsOf('.jm-tag--ok', null), self::declarationsOf('.jm a.jm-tag--ok', null));

        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $card = self::over(self::colour($theme['--jm-card-bg'] ?? ''), self::colour($theme['--jm-bg'] ?? ''));
            $tag = self::over(self::colour($theme['--jm-ok-bg'] ?? ''), $card);

            static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme['--jm-ok-text'] ?? ''), $tag), implode(', ', $selectors));
        }
    }

    public function testTheWebServerThatAnsweredIsAGreyTagWithASmallIcon(): void
    {
        static::assertSame([['display', 'flex'], ['margin-bottom', '20px']], self::declarationsOf('.jm-server', null));
        static::assertSame(
            [['display', 'inline-flex'], ['align-items', 'center'], ['gap', '5px'], ['min-width', '0'], ['padding', '1px 6px'], ['border', '1px solid var(--jm-border)'], ['border-radius', '6px'], ['background', 'var(--jm-surface-strong)'], ['color', 'var(--jm-muted)'], ['font-size', '12px'], ['font-weight', '400'], ['line-height', '16px'], ['overflow-wrap', 'anywhere']],
            self::declarationsOf('.jm-server__tag', null),
        );
        static::assertSame([['width', '13px'], ['height', '13px']], self::declarationsOf('.jm-server__tag .jm-icon', null));
    }

    public function testUnderEasyAdminTheCardsTakeItsFramesItsSpacesItsBadgesAndTheTonesOfItsDots(): void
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

        static::assertContains(['--jm-card-bg', 'var(--content-bg)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-card-head-bg', 'var(--form-fieldset-frame-bg)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-border', 'var(--border-color)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-border-subtle', 'var(--table-cell-border-color)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-muted', 'var(--text-muted)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertContains(['--jm-ok', 'var(--badge-success-tone)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertSame([['border-radius', 'var(--border-radius-lg)']], $easyAdmin('.jm--easyadmin .jm-card'));
        static::assertSame([['padding', 'var(--ea-sp-5) var(--ea-sp-8)']], $easyAdmin('.jm--easyadmin .jm-card__head'));
        static::assertSame([['padding', 'var(--ea-sp-6) var(--ea-sp-8)']], $easyAdmin('.jm--easyadmin .jm-card__body'));
        static::assertSame([['gap', 'var(--ea-sp-10)']], $easyAdmin('.jm--easyadmin .jm-columns__grid'));
        static::assertSame([['gap', 'var(--ea-sp-10)']], $easyAdmin('.jm--easyadmin .jm-columns__col'));
        static::assertSame([['margin-bottom', 'var(--ea-sp-10)']], $easyAdmin('.jm--easyadmin .jm-columns'));
        static::assertSame([['margin-bottom', 'var(--ea-sp-10)']], $easyAdmin('.jm--easyadmin .jm-server'));
        static::assertSame([], array_filter($easyAdmin('.jm.jm--easyadmin[data-jm-theme]'), static fn(array $declaration): bool => $declaration[0] === '--jm-card-dot-warn'), 'a warning gauge takes the colour of the text of a warning, the tone of EasyAdmin has 1.9:1 on white');
        static::assertContains(['--jm-card-dot-bad', 'var(--badge-danger-tone)'], $easyAdmin('.jm.jm--easyadmin[data-jm-theme]'));
        static::assertSame([], $easyAdmin('.jm--easyadmin .jm-card__mark'), 'it is a tag: it takes the shape of every badge');
        static::assertSame([['border-color', 'transparent'], ['border-radius', 'var(--badge-border-radius)'], ['background', 'var(--badge-secondary-bg)'], ['color', 'var(--badge-secondary-color)']], $easyAdmin('.jm--easyadmin .jm-server__tag'));
        static::assertSame([['border-color', 'color-mix(in srgb, var(--badge-success-tone) var(--badge-tint-border-amount), transparent)']], $easyAdmin('.jm--easyadmin .jm-tag.jm-tag--ok'));
    }

    public function testEveryBadgeHasTheShapeOfABadgeOfEasyAdminTwentyPixelsHigh(): void
    {
        $shape = [['display', 'inline-flex'], ['align-items', 'center'], ['justify-content', 'center'], ['padding', '1px 6px'], ['border', '1px solid var(--jm-border)'], ['border-radius', '6px'], ['font-size', '12px'], ['font-weight', '400'], ['letter-spacing', 'normal'], ['line-height', '16px'], ['white-space', 'nowrap']];
        foreach (['.jm-tag', '.jm-mark', '.jm-nav__badge'] as $badge) {
            static::assertSame($shape, \array_slice(self::declarationsOf($badge, null), 0, \count($shape)), $badge);
        }
        static::assertSame(20.0, self::badgeHeight());

        $server = array_column(self::declarationsOf('.jm-server__tag', null), 1, 0);
        static::assertSame(['1px 6px', '1px solid var(--jm-border)', '6px', '12px', '400', '16px'], [$server['padding'], $server['border'], $server['border-radius'], $server['font-size'], $server['font-weight'], $server['line-height']], 'the tag of the web server has the shape of a badge');

        static::assertSame([['flex', 'none'], ['background', 'var(--jm-surface-strong)'], ['color', 'var(--jm-muted)']], \array_slice(self::declarationsOf('.jm-mark', null), \count($shape)));
        static::assertSame([['position', 'relative'], ['min-width', '20px'], ['font-variant-numeric', 'tabular-nums']], \array_slice(self::declarationsOf('.jm-nav__badge', null), \count($shape)));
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
                if ($rule['selectors'] === ['.jm-tag', '.jm-mark', '.jm-nav__badge'] || $rule['selectors'] === ['.jm-method']) {
                    continue;
                }
                static::assertNotContains($property, self::BADGE_SIZING, implode(', ', $rule['selectors']) . ' { ' . $property . ' }');
            }
        }
    }

    public function testUnderEasyAdminEveryBadgeTakesTheRadiusAndTheSizeOfItsBadgesAndKeepsItsRegularWeight(): void
    {
        $easyAdmin = self::rules('jmonitor-easyadmin.css');
        $shape = array_values(array_filter($easyAdmin, static fn(array $rule): bool => \in_array('.jm--easyadmin .jm-nav__badge', $rule['selectors'], true)));

        static::assertCount(1, $shape);
        static::assertSame(['.jm--easyadmin .jm-tag', '.jm--easyadmin .jm-mark', '.jm--easyadmin .jm-nav__badge', '.jm--easyadmin .jm-method'], $shape[0]['selectors']);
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

    public function testUnderEasyAdminTheCountersOfTheNavigationTintTheirBorderThroughTheirTokenSoThatForcedColoursStillFillTheCriticalOne(): void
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

        static::assertSame([['--jm-warn-border', 'color-mix(in srgb, var(--badge-warning-tone) var(--badge-warning-tint-border-amount), transparent)']], $easyAdmin('.jm--easyadmin .jm-nav__badge--warn'));
        static::assertSame([['--jm-bad-border', 'color-mix(in srgb, var(--badge-danger-tone) var(--badge-tint-border-amount), transparent)']], $easyAdmin('.jm--easyadmin .jm-nav__badge--bad'));
        static::assertContains(['border-color', 'var(--jm-bad-border)'], self::declarationsOf('.jm-nav__badge--bad', null));
        static::assertContains(['border-color', 'var(--jm-warn-border)'], self::declarationsOf('.jm-nav__badge--warn', null));
        foreach (self::rules('jmonitor-easyadmin.css') as $rule) {
            foreach ($rule['selectors'] as $selector) {
                if (str_contains($selector, '.jm-nav__badge')) {
                    static::assertNotContains('border-color', array_column($rule['declarations'], 0), $selector);
                }
            }
        }
    }

    public function testTheTintOfTheCounterOfTheWarningsKeepsItsTextReadable(): void
    {
        foreach ([self::DARK, self::LIGHT] as $selectors) {
            $theme = self::theme($selectors);
            $header = self::over(self::colour($theme['--jm-header-bg'] ?? ''), self::colour($theme['--jm-bg'] ?? ''));
            $tint = self::over(self::colour($theme['--jm-warn-bg'] ?? ''), $header);

            static::assertGreaterThanOrEqual(4.5, self::contrast(self::colour($theme['--jm-warn'] ?? ''), $tint), implode(', ', $selectors));
        }
    }

    public function testUnderEasyAdminTheTabsArePillsInItsTokens(): void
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

        static::assertSame(['border-bottom' => '0'], $easyAdmin('.jm--easyadmin .jm-header'), 'a header without a tab takes no room');
        static::assertSame([['display', 'none']], self::declarationsOf('.jm-header__screens:empty', null));

        static::assertSame('wrap', $easyAdmin('.jm--easyadmin .jm-subnav')['flex-wrap'], 'the pills wrap rather than scroll');
        $pill = $easyAdmin('.jm--easyadmin .jm-subnav__item');
        static::assertSame(['var(--border-width) solid var(--border-color)', 'var(--border-radius-lg)', 'var(--text-muted)', 'var(--font-size-base)'], [$pill['border'], $pill['border-radius'], $pill['color'], $pill['font-size']], 'every pill is outlined');
        $filled = ['background' => 'var(--sidebar-menu-active-item-bg)', 'color' => 'var(--sidebar-menu-active-item-color)', 'box-shadow' => 'none'];
        static::assertSame($filled, $easyAdmin('.jm--easyadmin .jm-subnav__item[aria-current="page"]'));
        static::assertSame($filled, $easyAdmin('.jm--easyadmin .jm-subnav__item:hover'), 'a hovered pill is filled as the current one, without the underline of the standalone page');
        static::assertSame(['max-width' => 'none', 'margin' => '0 0 calc(var(--ea-sp-12) + var(--ea-sp-6))', 'padding' => '0'], $easyAdmin('.jm--easyadmin .jm-header__screens'));
        static::assertSame(['padding' => '0'], $easyAdmin('.jm--easyadmin .jm-main'));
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
        static::assertSame('0', $easyAdmin('.jm.jm--easyadmin[data-jm-theme]')['min-width'], 'the actions give way inside the header of EasyAdmin instead of widening the page');
        static::assertStringContainsString('<span class="jm-toolbar__note" title="Read right now, no period">Read right now, no period</span>', (string) file_get_contents(__DIR__ . '/../../templates/dashboard/_toolbar.html.twig'));
        static::assertSame(['border-box', 'var(--ea-control-height)'], [$easyAdmin('.jm--easyadmin .jm-segmented')['box-sizing'], $easyAdmin('.jm--easyadmin .jm-segmented')['height']]);
        static::assertSame('var(--ea-control-height)', $easyAdmin('.jm--easyadmin .jm-button')['height']);
        static::assertArrayNotHasKey('min-height', $easyAdmin('.jm--easyadmin .jm-button'));
        static::assertContains(['min-height', '32px'], self::declarationsOf('.jm-live', null), 'Live already has the height of a control of EasyAdmin');
    }

    private static function badgeHeight(): float
    {
        $shape = array_column(self::declarationsOf('.jm-nav__badge', null), 1, 0);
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

            if (!str_starts_with($prelude, '@media ') && !str_starts_with($prelude, '@container ') && !str_starts_with($prelude, '@keyframes ')) {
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
