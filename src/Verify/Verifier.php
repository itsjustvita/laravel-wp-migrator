<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Verify;

use ItsJustVita\WpMigrator\Import\ImportProgress;
use ItsJustVita\WpMigrator\Models\SeoMeta;

/**
 * Follows every old address on the new site and compares where it ends with
 * where its content is, then compares the titles and descriptions of the
 * pages with the imported ones.
 */
class Verifier
{
    private const int CHUNK = 8;

    public function __construct(
        private readonly OldAddresses $addresses,
        private readonly ImportedSeo $seo,
    ) {}

    public function verify(NewSite $site, ImportProgress $progress): Verification
    {
        $result = new Verification($site->url());

        $addresses = $this->addresses->all();
        $progress->start('old addresses', count($addresses));

        foreach (array_chunk($addresses, self::CHUNK) as $chunk) {
            $visits = $site->visit(array_values(array_unique([
                ...array_map(fn (OldAddress $address): string => $address->path, $chunk),
                ...array_filter(array_map(fn (OldAddress $address): ?string => $address->target, $chunk), is_string(...)),
            ])));

            foreach ($chunk as $address) {
                $result->add($address, $visits[$address->path], $address->target === null ? null : $visits[$address->target]);
                $progress->advance();
            }
        }

        $progress->finish();

        $pages = iterator_to_array($this->seo->all());
        $progress->start('pages', count($pages));

        foreach (array_chunk($pages, self::CHUNK, true) as $chunk) {
            $this->comparePages($site, $chunk, $result);

            foreach ($chunk as $ignored) {
                $progress->advance();
            }
        }

        $progress->finish();

        return $result;
    }

    /**
     * @param  array<string, SeoMeta|null>  $pages
     */
    private function comparePages(NewSite $site, array $pages, Verification $result): void
    {
        // Pages that answer with an error are reported with the old address that leads there.
        $visits = array_filter(
            $site->visit(array_map(strval(...), array_keys($pages))),
            fn (Visit $visit): bool => $visit->found() && ! $visit->external,
        );
        $html = $site->html(array_values(array_unique(array_map(fn (Visit $visit): string => $visit->url, $visits))));

        foreach ($visits as $address => $visit) {
            if (isset($html[$visit->url])) {
                $result->addPage($visit->url, Head::of($html[$visit->url]), $pages[$address]);
            }
        }
    }
}
