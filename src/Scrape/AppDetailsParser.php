<?php
declare(strict_types=1);

namespace ScriptFUSION\Porter\Provider\Steam\Scrape;

use ScriptFUSION\StaticClass;
use Symfony\Component\DomCrawler\Crawler;

final class AppDetailsParser
{
    use StaticClass;

    private const SINGLE_PLAYER_CATEGORY_ID = 2;

    /**
     * Multiplayer-related feature category IDs, as enumerated by Steam search ("Narrow by number of
     * players") plus MMO and Remote Play Together from the features list.
     */
    private const MULTIPLAYER_CATEGORY_IDS = [1, 9, 20, 24, 27, 36, 37, 38, 39, 44, 47, 48, 49];

    public static function tryParseStorePage(string $html): array
    {
        try {
            return self::parseStorePage($html);
        } catch (\InvalidArgumentException $exception) {
            // Promote empty node list to recoverable exception type.
            if ($exception->getMessage() === 'The current node list is empty.') {
                throw new InvalidMarkupException($exception->getMessage(), $exception->getCode(), $exception);
            }

            throw $exception;
        }
    }

    private static function parseStorePage(string $html): array
    {
        $html = self::sanitize($html);
        $crawler = new NativeCrawler($html);

        self::validate($crawler, $html);

        $name = self::parseAppName($crawler);
        $type = self::parseAppType($crawler);
        $genres = self::parseGenres($crawler);
        $tags = self::parseTags($crawler);
        $languages = self::parseLanguages($crawler);
        $categories = self::parseCategories($crawler);
        $single_player = isset($categories[self::SINGLE_PLAYER_CATEGORY_ID]);
        $multiplayer = array_intersect_key($categories, array_flip(self::MULTIPLAYER_CATEGORY_IDS));
        $vrx = self::parseVrExclusive($crawler);
        $adult = self::parseAdult($crawler);
        $capsule_url = self::parseCapsuleUrl($crawler);
        $main_capsule_url = self::parseMainCapsuleUrl($crawler);

        // Title area.
        $app_id = self::parseAppId($crawler);

        // Media area.
        [$videos, $screenshots] = self::parseMedia($crawler);

        // Header area.
        $blurb = self::parseBlurb($crawler);

        // Reviews area.
        $reviewsArea = $crawler->filter('.glance_ctn_responsive_left')->first();
        $release_date = self::parseReleaseDate($reviewsArea);
        $steam_release_date = self::parseSteamReleaseDate($crawler);
        $ea_date = self::parseEaDate($crawler);
        $developers = iterator_to_array(self::parseDevelopers($reviewsArea));
        $publishers = iterator_to_array(self::parsePublishers($reviewsArea));
        $franchises = iterator_to_array(self::parseFranchises($crawler));

        // Tags area.
        $canonical_id = ($appId = $crawler->filter('[data-appid]'))->count() ? +$appId->attr('data-appid') : null;

        // Purchase area.
        // A month-only release can have a positive Steam timestamp without an unlock countdown.
        $has_unlock_countdown = $crawler->filter('.game_area_comingsoon p:contains("unlock in")')->count() > 0;
        [$purchaseArea, $DEBUG_primary_sub_id] = self::findPrimaryPurchaseArea($crawler, $name, $canonical_id);
        $bundle_id = self::parseBundleId($purchaseArea);
        $free = self::parseFree($purchaseArea);
        $price = $free ? 0 : ($bundle_id ? self::calculateBundlePrice($purchaseArea) : self::parsePrice($purchaseArea));
        $discount_price = $free ? null : self::parseDiscountPrice($purchaseArea);
        $discount = $free ? 0 : self::parseDiscountPercentage($purchaseArea);

        // Reviews.
        [$positive_reviews, $negative_reviews, $steam_reviews] = self::parseReviews($crawler);

        // Platforms.
        $platforms = $purchaseArea->filter('.game_area_purchase_platform')->first();
        $windows = $platforms->filter('.win')->count() > 0;
        $linux = $platforms->filter('.linux')->count() > 0;
        $mac = $platforms->filter('.mac')->count() > 0;

        // System requirements (Windows, macOS and Linux).
        $system_requirements = SystemRequirementsParser::parseRequirements($crawler);

        // Steam Deck.
        $steam_deck = self::parseSteamDeckCompatibility($crawler);

        // Demo.
        $demo_id = self::parserDemoId($crawler);

        // Disclosures.
        $ai = self::parseIsAi($crawler);

        return compact(
            'name',
            'type',
            'app_id',
            'canonical_id',
            'blurb',
            'release_date',
            'steam_release_date',
            'has_unlock_countdown',
            'ea_date',
            'developers',
            'publishers',
            'franchises',
            'genres',
            'tags',
            'languages',
            'single_player',
            'multiplayer',
            'price',
            'discount_price',
            'discount',
            'vrx',
            'free',
            'adult',
            'videos',
            'screenshots',
            'positive_reviews',
            'negative_reviews',
            'steam_reviews',
            'windows',
            'linux',
            'mac',
            'system_requirements',
            'steam_deck',
            'demo_id',
            'bundle_id',
            'capsule_url',
            'main_capsule_url',
            'ai',
            'DEBUG_primary_sub_id',
        );
    }

    private static function validate(Crawler $crawler, string $html): void
    {
        if (!$bodyClassesElement = $crawler->filter('body')->attr('class')) {
            throw new InvalidMarkupException('Cannot parse body tag\'s class attribute: ' . $html);
        }

        $bodyClasses = explode(' ', $bodyClassesElement);

        if (!\in_array('v6', $bodyClasses, true)) {
            throw new ParserException('Unexpected version! Expected: v6.', ParserException::UNEXPECTED_VERSION);
        }

        if (!\in_array('app', $bodyClasses, true)) {
            $error = $crawler->filter('#error_box .error');

            if ($error->count()) {
                throw new SteamStoreException($error->text());
            }

            throw new ParserException('Unexpected page type! Expected: app.', ParserException::UNEXPECTED_TYPE);
        }
    }

    private static function parseAppName(Crawler $crawler): string
    {
        return $crawler->filter('.apphub_AppName')->text();
    }

    private static function parseAppId(Crawler $crawler): int
    {
        if (preg_match('[/app/(\d+)$]', $crawler->filter('.apphub_OtherSiteInfo > a')->attr('href'), $matches)) {
            return +$matches[1];
        }

        throw new ParserException('Could not parse canonical app ID.', ParserException::MISSING_APP_ID);
    }

    private static function parseAppType(Crawler $crawler): string
    {
        $type = mb_strtolower(
            preg_replace(
                '[^All (\w+?)s?$]',
                '$1',
                $crawler->filter('.breadcrumbs a:first-of-type')->text()
            )
        );

        if ($type === 'game') {
            if ($crawler->filter('.category_icon[src$="/ico_dlc.png"]')->count()) {
                return 'dlc';
            }

            if ($crawler->filter('.category_icon[src$="/ico_demo.gif"]')->count()) {
                return 'demo';
            }

            if ($crawler->filter('.game_area_mod_bubble')->count()) {
                return 'mod';
            }
        }

        if ($type === 'video' && $crawler->filter('.series_seasons:not(.extra_content_spacer)')->count()) {
            return 'series';
        }

        return $type;
    }

    /**
     * Parses the release date shown on the page, as declared by the publisher.
     *
     * This is the date Steam itself presents as the app's release date, matching the Store API. For early
     * access graduates it is the full release date, not the early access launch, and for re-releases of
     * older games it can predate the app's arrival on Steam.
     *
     * This is a best-effort, locale-dependent parse: null is returned when the date is absent or cannot
     * be parsed, such as "Coming soon" or a day-first format the parser misreads.
     */
    private static function parseReleaseDate(Crawler $reviewsArea): ?\DateTimeImmutable
    {
        $date = $reviewsArea->filter('.release_date > .date');

        try {
            $release_date = $date->count()
                ? new \DateTimeImmutable(self::normalizeDate($date->text()), new \DateTimeZone('UTC'))
                : null;
        } catch (\Exception $exception) {
            $release_date = null;
        }

        // If date includes time portion, assume it was mis-parsed.
        return $release_date && $release_date->format('G') ? null : $release_date;
    }

    /**
     * Normalises the comma in dates like "14 Aug, 2020", which Steam serves to sessions in some regions, to the
     * form PHP parses correctly. Read as-is, PHP mistakes such a date for a time on a day of the current month.
     */
    private static function normalizeDate(string $date): string
    {
        return trim(str_replace(',', '', $date));
    }

    /**
     * Parses the date the app first became available on Steam, from the locale-independent Unix timestamp
     * embedded in the reviews payload.
     *
     * This is when reviews began accruing: the early access launch for EA games and the Steam arrival for
     * re-releases of older games, which is why it differs from the declared release date
     * @see parseReleaseDate() in both directions. Valve also embeds planned dates for some unreleased
     * apps whose page declares only "Coming soon".
     *
     * Full timestamp precision is preserved. A null timestamp, or the absence of the payload, indicates
     * an unannounced date. Steam also emits non-positive timestamps for unannounced dates, so those are
     * treated as absent rather than mapped to the epoch.
     */
    private static function parseSteamReleaseDate(Crawler $crawler): ?\DateTimeImmutable
    {
        $reviews = $crawler->filter('[data-featuretarget=appreviews]');

        if (!$reviews->count()) {
            return null;
        }

        try {
            $props = \json_decode($reviews->attr('data-props'), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException|\InvalidArgumentException) {
            return null;
        }

        if (!\is_array($props) || !\array_key_exists('app_release_date', $props)) {
            return null;
        }

        // A timestamp at or before the epoch denotes an absent date.
        if (is_numeric($timestamp = $props['app_release_date']) && $timestamp > 0) {
            return \DateTimeImmutable::createFromTimestamp((int)$timestamp);
        }

        return null;
    }

    /**
     * Parses the date the app was released into early access.
     *
     * The line exists only for apps that entered early access from about 2021, otherwise absent; therefore null does
     * not necessarily imply the app was never in early access. Unlike the timestamp parsed from
     * {@see parseSteamReleaseDate()}, Valve does not move this date forward when an app leaves early access.
     *
     * The line has no class or attribute of its own, so it is located by its English label, which the store page
     * request pins with the 'l=english' parameter ({@see ScrapeAppDetails::getUrl()}).
     */
    private static function parseEaDate(Crawler $crawler): ?\DateTimeImmutable
    {
        $date = $crawler->filterXPath(
            '//b[normalize-space(.) = "Early Access Release Date:"]/following-sibling::text()[1]'
        );

        try {
            $ea_date = $date->count()
                ? new \DateTimeImmutable(self::normalizeDate($date->text()), new \DateTimeZone('UTC'))
                : null;
        } catch (\Exception $exception) {
            $ea_date = null;
        }

        // If date includes time portion, assume it was mis-parsed.
        return $ea_date && $ea_date->format('G') ? null : $ea_date;
    }

    /**
     * @return int[] [positive, negative, steam]
     */
    private static function parseReviews(Crawler $crawler): array
    {
        $reviews = $crawler->filter('[data-featuretarget=appreviews]');

        if (!$reviews->count()) {
            return [0, 0, 0];
        }

        $data = \json_decode($reviews->attr('data-props'), true, flags: JSON_THROW_ON_ERROR);

        if (!$options = $data['filter_options'] ?? null) {
            return [0, 0, 0];
        }

        return [
            $options['nReviewsPositive'],
            $options['nReviewsNegative'],
            $options['nReviewsSteamPurchase'],
        ];
    }

    /**
     * @return \Traversable[name => id]
     */
    private static function parseDevelopers(Crawler $crawler): \Traversable
    {
        foreach ($crawler->filter('#developers_list > a') as $a) {
            yield trim($a->nodeValue) => self::filterDevlisherUrl($a->attributes['href']->value);
        }
    }

    private static function parsePublishers(Crawler $crawler): \Traversable
    {
        foreach ($crawler->filter('.dev_row > .summary.column:not([id]) > a') as $a) {
            yield trim($a->nodeValue) => self::filterDevlisherUrl($a->attributes['href']->value);
        }
    }

    /**
     * @return \Traversable<string, string> Homepage ID to franchise name.
     */
    private static function parseFranchises(Crawler $crawler): \Traversable
    {
        $links = $crawler->filterXPath(
            '//*[@id="genresAndManufacturer"]//div[normalize-space(b)="Franchise:"]/a[contains(@href,"/franchise/")]'
        );

        foreach ($links as $a) {
            if (preg_match(
                '[^(?:https?://store\.steampowered\.com)?/franchise/([^/?#]+)]',
                $a->attributes['href']->value,
                $matches
            )) {
                yield $matches[1] => trim($a->nodeValue);
            }
        }
    }

    private static function parseTags(Crawler $crawler): array
    {
        if (preg_match('[InitAppTagModal\(\h*\d+,\s*([^\v]+),\v]', $crawler->html(), $matches)) {
            return \json_decode($matches[1], true);
        }

        return [];
    }

    private static function parseGenres(Crawler $crawler): array
    {
        return $crawler->filter('.details_block a[href*="/genre/"]')->each(
            self::trimNodeText(...)
        );
    }

    /**
     * Parses all feature categories in the page sidebar as an ID to label map.
     *
     * IDs are locale-independent, unlike labels, which Valve occasionally renames (e.g. "Online
     * Multi-Player" became "Online PvP"). Supports both the current markup and the legacy markup where
     * each category has separate icon and name links.
     *
     * @return string[] [id => label]
     */
    private static function parseCategories(Crawler $crawler): array
    {
        $categories = [];

        foreach ($crawler->filter('#category_block a[href*="category2="]') as $anchor) {
            if (!preg_match('[category2=(\d+)]', $anchor->getAttribute('href'), $matches)) {
                continue;
            }

            // Icon-only links have no text; the name link that follows carries the label.
            if (($label = trim($anchor->textContent)) === '') {
                continue;
            }

            $categories[+$matches[1]] ??= $label;
        }

        return $categories;
    }

    private static function parseLanguages(Crawler $crawler): array
    {
        return $crawler->filter('.game_language_options tr:not(.unsupported) > td:first-child')->each(
            self::trimNodeText(...)
        );
    }

    /**
     * Parses the price in the specified purchase area.
     *
     * The price is the regular purchase price when not discounted, or the original price when discounted.
     *
     * @param Crawler $purchaseArea Purchase area.
     *
     * @return int|null Price if integer, 0 if app is free and null if app has no price (i.e. not for sale).
     */
    private static function parsePrice(Crawler $purchaseArea): ?int
    {
        // Not present when discounted.
        $priceElement = $purchaseArea->filter('.game_purchase_price');
        $discountElement = $purchaseArea->filter('.discount_original_price');

        if (\count($priceElement) || \count($discountElement)) {
            $price = self::trimNodeText(\count($priceElement) ? $priceElement : $discountElement);

            if (preg_match('[^\$\d+\.\d\d$]', $price)) {
                return self::filterNumbers($price);
            }
        }

        return $purchaseArea->filter('.game_purchase_action')->count() ? 0 : null;
    }

    private static function parseDiscountPrice(Crawler $purchaseArea): ?int
    {
        $discountPriceElement = $purchaseArea->filter('.discount_final_price');

        if (\count($discountPriceElement)) {
            return self::filterNumbers($discountPriceElement->text());
        }

        return null;
    }

    private static function parseDiscountPercentage(Crawler $purchaseArea): int
    {
        $element = $purchaseArea->filter('.discount_pct, .bundle_base_discount');

        return $element->count() ? self::filterNumbers($element->text()) : 0;
    }

    private static function parseBundleId(Crawler $purchaseArea): ?int
    {
        if (!($input = $purchaseArea->filter('input[name=bundleid]'))->count()) {
            return null;
        }

        return +$input->attr('value');
    }

    private static function calculateBundlePrice(Crawler $purchaseArea): int
    {
        $data = $purchaseArea->getNode(0)->parentNode->getAttribute('data-ds-bundle-data');
        $json = json_decode($data, true, flags: JSON_THROW_ON_ERROR);

        return array_reduce(
            $json['m_rgItems'],
            static fn (int $acc, array $item) => $acc + $item['m_nBasePriceInCents'],
            0
        );
    }

    private static function parseVrExclusive(Crawler $crawler): bool
    {
        return $crawler->filter('[data-featuretarget=game-notice-vr-required]')->count() > 0;
    }

    private static function parseFree(Crawler $crawler): bool
    {
        if ($crawler->count()) {
            if (str_contains($crawler->attr('aria-labelledby') ?? '', '_free_')) {
                return true;
            }

            if (($form = $crawler->filter('form'))->count()) {
                return str_contains($form->attr('action'), '/addfreelicense/');
            }
        }

        return false;
    }

    private static function parseAdult(Crawler $crawler): bool
    {
        return $crawler->filter('.mature_content_notice')->count() === 1;
    }

    /**
     * Parses the media carousel, decoding its payload only once.
     *
     * Each video is guaranteed `title` and `category` keys, which are null when Valve omits them (e.g. older
     * apps), plus a `category_label` key with the display label shown alongside the title in the video player.
     *
     * @return array{0: array, 1: array} [videos, screenshots]
     */
    private static function parseMedia(Crawler $crawler): array
    {
        $reel = $crawler->filter('.gamehighlight_desktopcarousel[data-props]');

        if ($reel->count() === 1) {
            $props = json_decode($reel->attr('data-props'), true, flags: JSON_THROW_ON_ERROR);

            $videos = array_map(
                static function (array $trailer): array {
                    $trailer += ['title' => null, 'category' => null];
                    $trailer['category_label'] = ($category = $trailer['category'])
                        ? TrailerCategory::tryFrom($category)?->label()
                        : null;

                    return $trailer;
                },
                $props['trailers']
            );

            return [$videos, $props['screenshots']];
        }

        return [[], []];
    }

    private static function parseBlurb(Crawler $crawler): ?string
    {
        return ($snippet = $crawler->filter('.game_description_snippet'))->count()
            ? trim($snippet->text())
            : $crawler->filter('meta[name=Description]')->attr('content');
    }

    private static function trimNodeText(Crawler $crawler): string
    {
        return trim($crawler->text());
    }

    /**
     * Filters the specified input string so only numbers remain and casts to numeric.
     *
     * @param string $input Input string.
     *
     * @return int Filtered string as numeric value.
     */
    private static function filterNumbers(string $input): int
    {
        return +preg_replace('[\D]', '', $input);
    }

    /**
     * Filters the specified developer/publisher URL so only the devlisher's identifier remains.
     *
     * @param string $url Developer/publisher URL.
     *
     * @return string|null Devlisher ID.
     */
    private static function filterDevlisherUrl(string $url): ?string
    {
        if (preg_match('[(?:developer|publisher|curator)/([^?]+)]', $url, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Finds the "primary" purchase area within the specified crawler instance, that is, the purchase area representing
     * the main package for this app. When applicable, the app title will be compared against game purchase areas to
     * find the best match.
     *
     * @param Crawler $crawler Crawler instance.
     * @param string $title App title.
     * @param ?int $appId Optional. App ID. May be null when parsing a hardware app.
     *
     * @return (Crawler|?int)[] [
     *     Crawler containing the primary purchase area node if found, otherwise a crawler with no nodes.,
     *     Primary sub ID.,
     * ]
     */
    private static function findPrimaryPurchaseArea(Crawler $crawler, string $title, ?int $appId): array
    {
        // Detect if game is free.
        if ($appId &&
            count($purchaseArea = $crawler->filter("[aria-labelledby=game_area_purchase_section_free_$appId]"))) {
            return [$purchaseArea, null];
        }

        // Detect if game is multi-sub.
        if (count($purchaseAreas = self::filterPurchaseAreas($crawler))) {
            // Collect purchase area titles.
            foreach ($purchaseAreas as $purchaseArea) {
                if (!$subId = self::findPurchaseAreaSubId($purchaseArea = new NativeCrawler($purchaseArea))) {
                    continue;
                }

                // Use sub if title matches exactly.
                if (($titles[$subId] = $purchaseArea->filter('.title')->text()) === "Buy $title") {
                    return [$purchaseArea, $subId];
                }
            }

            if (isset($titles)) {
                // If there is exactly one non-package, pick it.
                if (count($nonPackage = self::filterNonPackages($purchaseAreas)) === 1) {
                    return [$nonPackage, self::findPurchaseAreaSubId($nonPackage)];
                }

                // Count how many purchase areas contain product title.
                if (count(array_filter($titles, static fn (string $t) => str_contains($t, $title))) > 1) {
                    // If more than one, use purchase area with the lowest sub ID.
                    ksort($titles);
                }

                // Use first purchase area regardless of whether that area actually contains the title.
                // This is mostly applicable to non-game apps.
                return [
                    self::findPurchaseAreaBySubId($purchaseAreas, key($titles)),
                    key($titles),
                ];
            }
        }

        // Pick first purchase area with platforms defined that is not a demo area.
        return [$purchaseAreas->eq(0), null];
    }

    private static function filterPurchaseAreas(Crawler $crawler): Crawler
    {
        // Pick purchase areas with platform icons.
        // TODO: Use :has when supported, since there may be multiple platform_img elements, duplicating work.
        //     https://github.com/symfony/symfony/pull/49388
        $purchaseAreas = $crawler->filter(
            '#game_area_purchase .game_area_purchase_game:not(.demo_above_purchase)
                > .game_area_purchase_platform > .platform_img'
        );

        if (!$purchaseAreas->count()) {
            // Empty crawler.
            return $purchaseAreas;
        }

        return new NativeCrawler($purchaseAreas->each(
            static fn (Crawler $crawler) => $crawler->closest('.game_area_purchase_game')->getNode(0)
        ));
    }

    private static function filterNonPackages(Crawler $purchaseAreas): Crawler
    {
        return $purchaseAreas->reduce(fn (Crawler $crawler) => !$crawler->filter('.btn_packageinfo')->count());
    }

    private static function findPurchaseAreaSubId(Crawler $crawler): ?int
    {
        if (count($subId = $crawler->filter('input[name=subid]'))) {
            return (int)$subId->attr('value') ?: null;
        }

        return null;
    }

    private static function findPurchaseAreaBySubId(Crawler $crawler, int $subId): Crawler
    {
        return $crawler->filter("#game_area_purchase_section_add_to_cart_$subId");
    }

    private static function parseSteamDeckCompatibility(Crawler $crawler): ?SteamDeckCompatibility
    {
        $config = $crawler->filter('#application_config');

        if (count($config) && $deckCompatJson = $config->attr('data-hardwarecompatibility')) {
            $deckCompat = \json_decode($deckCompatJson, true, 512, JSON_THROW_ON_ERROR);

            if ($deckCompat['resolved_category'] !== null) {
                return SteamDeckCompatibility::fromId($deckCompat['resolved_category']);
            }
        }

        return null;
    }

    private static function parserDemoId(Crawler $crawler): ?int
    {
        // Type 1: demo button in purchase area, type 2: demo button in sidebar.
        $demoLink = $crawler->filter('#demoGameBtn > a, .download_demo_button a');

        if (count($demoLink) && $demoId = preg_replace('[.*?steam://install/(\d+).*]', '$1', $demoLink->attr('href'))) {
            return +$demoId;
        }

        return null;
    }

    private static function parseCapsuleUrl(Crawler $crawler): string
    {
        return $crawler->filter('meta[itemprop=image]')->attr('content');
    }

    private static function parseMainCapsuleUrl(Crawler $crawler): string
    {
        return ($src = $crawler->filter('link[rel=image_src]'))->count() ? $src->attr('href') : '';
    }

    private static function parseIsAi(NativeCrawler $crawler): bool
    {
        return $crawler->filter('#game_area_content_descriptors > h2')
            ->reduce(fn ($crawler) => str_starts_with($crawler->text(), 'AI'))
            ->count() > 0
        ;
    }

    /**
     * Strips the script containing the ShowComparisonDialog function from the specified HTML source. This JS function
     * includes quoted markup, which breaks the parser on pages where games are sold in "editions". This should not
     * be necessary once a proper native parser is implemented.
     *
     * @see https://github.com/symfony/symfony/pull/54383
     */
    private static function sanitize(string $html): string
    {
        return preg_replace('[<script>(.(?!</script>))*function ShowComparisonDialog.*?</script>]s', '', $html);
    }
}
