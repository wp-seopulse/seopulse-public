<?php

/**
 * Where the internal link suggestions find the contents that could be linked to.
 *
 * @package SEOPulse\Modules\Content
 * @since 1.9.5
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Content;

if (!defined('ABSPATH')) {
    exit;
}

interface LinkCandidateStore
{
    /**
     * Published contents whose title or text may talk about one of the terms (a loose search: the
     * suggester does the exact matching and the ranking).
     *
     * @param list<string> $terms      Normalised search terms (stems), any of them may match.
     * @param list<int>    $excludeIds Contents to leave out.
     * @return list<array{id:int,title:string,slug:string,type:string,content:string}> Most likely first.
     */
    public function search(array $terms, array $excludeIds, int $limit): array;
}
