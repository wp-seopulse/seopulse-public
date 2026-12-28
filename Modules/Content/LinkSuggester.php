<?php

/**
 * Suggests the contents of the site that a content could link to.
 *
 * How a candidate is judged, for each focus keyword of the content being written:
 *  - the keyword is in the candidate's title ........................ 45 (part of its words: up to 25)
 *  - the candidate targets that keyword itself (its focus keyword) .. 40 (a close one: 25)
 *  - the keyword is in the candidate's URL slug ..................... 10
 *  - the keyword is in the candidate's text ......................... 5 per use, up to 25
 * The candidate's relevance is its best keyword (a secondary keyword counts 85 %), plus 5 for each
 * other keyword it matches (up to 10), plus 10 when one of its own phrases already appears in the
 * text being written, which means a link can be placed right now. Below the minimum score
 * (15, filterable) a candidate is not suggested.
 *
 * Left out, always: the content itself, its translations, contents that are not public (draft,
 * private, password), contents marked noindex, and contents the text already links to. Words are
 * compared by stem in French and English, like the keyword checks.
 *
 * The ranking is plain PHP on a bounded list of candidates, so it is testable without a database.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit();
}

use SEOPulse\Core\Constants\PostMeta;
use SEOPulse\Core\Text\KeywordMatcher;
use SEOPulse\Core\Text\Stemmer;

final class LinkSuggester
{
    public const MIN_SCORE = 15;

    /** Candidates read from the store before ranking. */
    public const CANDIDATES = 60;

    /** Terms sent to the search. */
    private const MAX_TERMS = 8;

    /** Share of the score a secondary keyword brings. */
    private const SECONDARY_FACTOR = 0.85;

    /** Phrases of a candidate proposed as anchor text. */
    private const MAX_ANCHORS = 3;

    /** @var callable(int): list<string> */
    private $focusOf;

    /** @var callable(int): bool */
    private $isIndexable;

    /** @var callable(int): string */
    private $urlOf;

    /**
     * @param callable(int): list<string> $focusOf     Focus keywords of a content, as typed.
     * @param callable(int): bool         $isIndexable Whether search engines may index it (false for noindex).
     * @param callable(int): string       $urlOf       Its public URL ('' when it has none).
     */
    public function __construct(
        private LinkCandidateStore $store,
        callable $focusOf,
        callable $isIndexable,
        callable $urlOf,
    ) {
        $this->focusOf = $focusOf;
        $this->isIndexable = $isIndexable;
        $this->urlOf = $urlOf;
    }

    /**
     * The suggester wired on WordPress: wpdb candidates, post meta for keywords and robots, permalinks.
     *
     * @param string[] $only Post types to restrict to (those the site allows only; empty = all of them).
     */
    public static function forSite(array $only = []): self
    {
        /**
         * Post types the internal link suggestions pick from.
         *
         * @since 1.9.5
         * @param string[] $post_types Default: post and page.
         */
        $types = array_values(
            array_map('strval', (array) apply_filters('seopulse_internal_links_post_types', ['post', 'page'])),
        );
        if ($only !== []) {
            $types = array_values(array_intersect($types, array_map('strval', $only)));
        }

        return new self(
            new WpdbLinkCandidateStore(array_values(array_map('strval', $types))),
            static function (int $id): array {
                $keywords = get_post_meta($id, PostMeta::FOCUS_KEYWORDS, true);
                if (!is_array($keywords) || $keywords === []) {
                    $keywords = [(string) get_post_meta($id, PostMeta::FOCUS_KEYWORD, true)];
                }

                return array_values(
                    array_filter(
                        array_map(static fn($k): string => is_scalar($k) ? trim((string) $k) : '', $keywords),
                        static fn(string $k): bool => $k !== '',
                    ),
                );
            },
            static function (int $id): bool {
                $meta = get_post_meta($id, PostMeta::META_SEO, true);
                $robots = is_array($meta) ? (string) ($meta['robots'] ?? '') : '';
                $indexed = !str_contains($robots, 'noindex');

                /**
                 * Whether a content may be suggested as a link target (false for noindex contents by default).
                 *
                 * @since 1.9.5
                 * @param bool $indexable Default: not marked noindex in SEOPulse.
                 * @param int  $post_id   The candidate.
                 */
                return (bool) apply_filters('seopulse_internal_links_indexable', $indexed, $id);
            },
            static fn(int $id): string => (string) get_permalink($id),
        );
    }

    /**
     * @param list<string> $keywords   Focus keywords of the content, the first one is the primary keyword.
     * @param string       $content    Text being written (HTML or plain), to find what it already links to and
     *     where a link fits.
     * @param list<string> $linkedUrls Addresses the text links to, when the editor knows more than the saved text.
     * @param list<int>    $excludeIds Contents to leave out besides the content itself (its translations).
     * @param string       $lang       Stem language of the content ('fr', 'en' or '').
     * @param string       $home       Address of the site, to resolve the relative links of the text ("/page/").
     * @param int          $perType    Most suggestions of one post type (0 = no limit), so pages cannot crowd out
     *     posts or the reverse.
     * @return
     *     list<array{id:int,title:string,slug:string,type:string,score:int,reasons:list<string>,matched:list<string>,anchors:list<string>}>
     */
    public function suggest(
        int $postId,
        array $keywords,
        string $content = '',
        array $linkedUrls = [],
        int $limit = 5,
        array $excludeIds = [],
        string $lang = '',
        string $home = '',
        int $perType = 0,
    ): array {
        $normalized = [];
        foreach ($keywords as $keyword) {
            $norm = KeywordMatcher::normalize(trim((string) $keyword));
            if ($norm !== '' && !in_array($norm, array_column($normalized, 'norm'), true)) {
                $normalized[] = ['raw' => trim((string) $keyword), 'norm' => $norm];
            }
        }
        if ($normalized === []) {
            return [];
        }

        $exclude = array_values(array_unique(array_merge([$postId], array_map('intval', $excludeIds))));
        $candidates = $this->store->search($this->terms($normalized, $lang), $exclude, self::CANDIDATES);

        $linked = $this->linkedSet($content, $linkedUrls, $home);
        $currentNorm = KeywordMatcher::normalize(self::plain($content));
        $minScore = max(0, (int) apply_filters('seopulse_internal_links_min_score', self::MIN_SCORE));

        $scored = [];
        foreach ($candidates as $position => $candidate) {
            $id = (int) $candidate['id'];
            if (in_array($id, $exclude, true) || !($this->isIndexable)($id)) {
                continue;
            }
            $url = (string) ($this->urlOf)($id);
            if ($url === '' || isset($linked[self::urlKey($url, $home)])) {
                continue;
            }

            $row = KeywordMatcher::withStemLanguage(
                $lang,
                fn(): array => $this->judge($candidate, $normalized, $currentNorm),
            );
            if ($row['score'] < $minScore) {
                continue;
            }

            $row['position'] = $position;
            $scored[] = $row;
        }

        usort(
            $scored,
            static fn(array $a, array $b): int => [$b['score'], $a['position']] <=> [$a['score'], $b['position']],
        );

        /**
         * Most internal link suggestions of one post type (0 = no limit).
         *
         * @since 1.9.5
         * @param int $per_type Requested limit.
         * @param int $post_id  The content being written.
         */
        $perType = max(0, (int) apply_filters('seopulse_internal_links_per_type', $perType, $postId));
        $limit = max(1, $limit);

        $out = [];
        $counts = [];
        foreach ($scored as $row) {
            if ($perType > 0) {
                $counts[$row['type']] = ($counts[$row['type']] ?? 0) + 1;
                if ($counts[$row['type']] > $perType) {
                    continue;
                }
            }
            unset($row['position']);
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Score and reasons of one candidate (the stem language is already set).
     *
     * @param array{id:int,title:string,slug:string,type:string,content:string} $candidate
     * @param list<array{raw:string,norm:string}>                                $keywords
     * @return
     *     array{id:int,title:string,slug:string,type:string,score:int,reasons:list<string>,matched:list<string>,anchors:list<string>}
     */
    private function judge(array $candidate, array $keywords, string $currentNorm): array
    {
        $title = KeywordMatcher::normalize($candidate['title']);
        $slug = KeywordMatcher::normalize(str_replace(['-', '_'], ' ', $candidate['slug']));
        $body = KeywordMatcher::normalize(self::plain($candidate['content']));

        $theirs = [];
        foreach (($this->focusOf)((int) $candidate['id']) as $focus) {
            $norm = KeywordMatcher::normalize(trim((string) $focus));
            if ($norm !== '') {
                $theirs[] = ['raw' => trim((string) $focus), 'norm' => $norm];
            }
        }

        $best = 0.0;
        $matched = [];
        $reasons = [];
        $matchedN = 0;

        foreach ($keywords as $index => $keyword) {
            $score = 0;
            $kwFlag = [];
            $norm = $keyword['norm'];

            if (KeywordMatcher::containsPhrase($title, $norm, true)) {
                $score += 45;
                $kwFlag[] = 'title';
            } else {
                $share = self::wordShare($title, $norm);
                if ($share >= 0.5 && str_contains($norm, ' ')) {
                    $score += (int) floor(25 * $share);
                    $kwFlag[] = 'title';
                }
            }

            foreach ($theirs as $focus) {
                if (
                    $focus['norm'] === $norm ||
                    Stemmer::stemPhrase($focus['norm'], KeywordMatcher::stemLanguage()) ===
                        Stemmer::stemPhrase($norm, KeywordMatcher::stemLanguage())
                ) {
                    $score += 40;
                    $kwFlag[] = 'focus_keyword';
                    break;
                }
                if (
                    KeywordMatcher::containsPhrase($focus['norm'], $norm, true) ||
                    KeywordMatcher::containsPhrase($norm, $focus['norm'], true)
                ) {
                    $score += 25;
                    $kwFlag[] = 'focus_keyword';
                    break;
                }
            }

            if (KeywordMatcher::containsPhrase($slug, $norm, true)) {
                $score += 10;
                $kwFlag[] = 'slug';
            }

            $uses = KeywordMatcher::countPhrase($body, $norm, true);
            if ($uses > 0) {
                $score += min(25, $uses * 5);
                $kwFlag[] = 'content';
            }

            $score = min(100, $score);
            if ($score > 0) {
                ++$matchedN;
                $matched[] = $keyword['raw'];
                $reasons = array_merge($reasons, $kwFlag);
            }

            $best = max($best, $score * ($index === 0 ? 1.0 : self::SECONDARY_FACTOR));
        }

        $total = $best + min(10, max(0, $matchedN - 1) * 5);

        // Phrases of the candidate that the text being written already contains: where a link can go.
        $anchors = [];
        $phrases = array_merge(array_column($theirs, 'raw'), array_map(static fn(string $m): string => $m, $matched), [
            trim(html_entity_decode($candidate['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8')),
        ]);
        foreach ($phrases as $phrase) {
            $norm = KeywordMatcher::normalize($phrase);
            if ($norm === '' || $currentNorm === '' || !KeywordMatcher::containsPhrase($currentNorm, $norm, true)) {
                continue;
            }
            if (!in_array($phrase, $anchors, true)) {
                $anchors[] = $phrase;
            }
            if (count($anchors) >= self::MAX_ANCHORS) {
                break;
            }
        }
        if ($anchors !== [] && $total > 0) {
            $total += 10;
            $reasons[] = 'anchor';
        }

        return [
            'id' => (int) $candidate['id'],
            'title' => $candidate['title'],
            'slug' => $candidate['slug'],
            'type' => $candidate['type'],
            'score' => (int) min(100, round($total)),
            'reasons' => array_values(array_unique($reasons)),
            'matched' => array_values(array_unique($matched)),
            'anchors' => $anchors,
        ];
    }

    /**
     * Search terms: the stem of each significant word of the keywords.
     *
     * @param list<array{raw:string,norm:string}> $keywords
     * @return list<string>
     */
    private function terms(array $keywords, string $lang): array
    {
        $terms = [];
        foreach ($keywords as $keyword) {
            foreach (explode(' ', $keyword['norm']) as $word) {
                $word = Stemmer::stem($word, $lang);
                if (strlen($word) >= 3 && !in_array($word, $terms, true)) {
                    $terms[] = $word;
                }
            }
        }

        return array_slice($terms, 0, self::MAX_TERMS);
    }

    /** Share of the words of a keyword found (by stem) among the words of a text. */
    private static function wordShare(string $normText, string $normKeyword): float
    {
        $words = array_filter(explode(' ', $normKeyword), static fn(string $w): bool => $w !== '');
        if ($words === []) {
            return 0.0;
        }
        $found = 0;
        foreach ($words as $word) {
            if (KeywordMatcher::containsPhrase($normText, $word, true)) {
                ++$found;
            }
        }

        return $found / count($words);
    }

    /**
     * Addresses already linked, from the text and from what the editor reports.
     *
     * @param list<string> $linkedUrls
     * @return array<string,true>
     */
    private function linkedSet(string $content, array $linkedUrls, string $home): array
    {
        $urls = array_map('strval', $linkedUrls);
        if ($content !== '' && preg_match_all('/<a\s[^>]*?href\s*=\s*(["\'])(.*?)\1/is', $content, $matches) > 0) {
            $urls = array_merge($urls, $matches[2]);
        }

        $set = [];
        foreach ($urls as $url) {
            $key = self::urlKey(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $home);
            if ($key !== '') {
                $set[$key] = true;
            }
        }

        return $set;
    }

    /** An address without scheme, "www.", query, fragment and trailing slash, in lower case. */
    public static function urlKey(string $url, string $home = ''): string
    {
        $url = trim($url);
        if ($home !== '' && str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $url = rtrim($home, '/') . $url;
        }
        $url = strtolower($url);
        $url = (string) preg_replace('#^(?:https?:)?//#', '', $url);
        $url = (string) preg_replace('#^www\.#', '', $url);
        $url = (string) preg_replace('#[?\#].*$#', '', $url);

        return rtrim($url, '/');
    }

    /** Text of an HTML fragment, shortcodes removed. */
    private static function plain(string $html): string
    {
        $text = (string) preg_replace('/\[\/?[a-z_][^\]]*\]/i', ' ', $html);
        $text = strip_tags($text);

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
