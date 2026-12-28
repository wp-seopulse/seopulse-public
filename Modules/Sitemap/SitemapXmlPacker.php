<?php

/**
 * Streaming XML sitemap page packer.
 *
 * @package SEOPulse\Modules\Sitemap
 */

declare(strict_types=1);

namespace SEOPulse\Modules\Sitemap;

/**
 * Packs already-filtered URL data into pages using the final rendered XML byte size.
 *
 * The packer deliberately receives an iterable so candidate URL batches can be streamed
 * without materialising the complete sitemap in memory.
 */
final class SitemapXmlPacker
{
    private int $maxBytes;
    private int $maxUrls;

    public function __construct(int $maxBytes, int $maxUrls)
    {
        $this->maxBytes = max(1, $maxBytes);
        $this->maxUrls = max(1, $maxUrls);
    }

    /**
     * Return one packed page (1-based), preserving the order of the input iterable.
     *
     * @param iterable<mixed> $items
     * @param callable(mixed): string $render
     * @return array<int, mixed>
     */
    public function getPage(
        iterable $items,
        callable $render,
        string $header,
        string $footer,
        int $requestedPage,
    ): array {
        $requestedPage = max(1, $requestedPage);
        foreach ($this->iteratePages($items, $render, $header, $footer) as $pageNumber => $pageItems) {
            if ($pageNumber === $requestedPage) {
                return $pageItems;
            }
        }

        return [];
    }

    /** Count the non-empty pages using the exact same packing rules as getPage(). */
    public function countPages(iterable $items, callable $render, string $header, string $footer): int
    {
        $count = 0;
        foreach ($this->iteratePages($items, $render, $header, $footer) as $_pageNumber => $_pageItems) {
            $count++;
        }

        return $count;
    }

    /**
     * @param iterable<mixed> $items
     * @param callable(mixed): string $render
     * @return iterable<int, array<int, mixed>>
     */
    private function iteratePages(iterable $items, callable $render, string $header, string $footer): iterable
    {
        $pageNumber = 1;
        $pageItems = [];
        $pageBytes = strlen($header) + strlen($footer);
        $pageCount = 0;
        $wrapperBytes = $pageBytes;

        foreach ($items as $item) {
            $entry = $render($item);
            $entryBytes = strlen($entry);

            // A single node that cannot fit in an otherwise empty document is not emitted.
            if ($wrapperBytes + $entryBytes > $this->maxBytes) {
                continue;
            }

            if ($pageCount > 0 && ($pageCount >= $this->maxUrls || $pageBytes + $entryBytes > $this->maxBytes)) {
                yield $pageNumber => $pageItems;
                $pageNumber++;
                $pageItems = [];
                $pageBytes = $wrapperBytes;
                $pageCount = 0;
            }

            $pageItems[] = $item;
            $pageBytes += $entryBytes;
            $pageCount++;
        }

        if ($pageCount > 0) {
            yield $pageNumber => $pageItems;
        }
    }
}
