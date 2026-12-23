<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Verify;

use ItsJustVita\WpMigrator\Content\Urls\SiteUrls;
use ItsJustVita\WpMigrator\Models\Redirect;
use ItsJustVita\WpMigrator\Redirects\OldUrls;
use ItsJustVita\WpMigrator\Redirects\RedirectPath;
use ItsJustVita\WpMigrator\Source\WpDatabase;

/**
 * The addresses of the old site and the redirects stored for them.
 */
class OldAddresses
{
    public function __construct(
        private readonly OldUrls $urls,
        private readonly SiteUrls $site,
        private readonly WpDatabase $db,
    ) {}

    /**
     * @return list<OldAddress>
     */
    public function all(): array
    {
        $redirects = Redirect::query()->orderBy('id')->pluck('to_path', 'from_path')->all();
        $slash = str_ends_with((string) $this->db->option('permalink_structure'), '/');
        $front = RedirectPath::normalise($this->site->requestPath('/'));

        $addresses = [$front => new OldAddress(RedirectPath::encode($front), null, 'front page')];
        $hidden = [];
        $taken = [];

        foreach ($this->urls->candidates() as $candidate) {
            $to = $candidate->to === null ? null : RedirectPath::normalise($candidate->to);

            if ($candidate->public && $to !== null) {
                $taken[$to] = true;
            }

            foreach ($candidate->from as $from) {
                $from = RedirectPath::normalise($from);

                if (! $candidate->public) {
                    $hidden[$from] = $to;
                } elseif (! isset($addresses[$from])) {
                    $path = RedirectPath::encode($from);

                    $addresses[$from] = new OldAddress(
                        $slash && $path !== '/' && ! str_contains($path, '?') ? $path.'/' : $path,
                        $candidate->to,
                        $candidate->label,
                        planned: $candidate->to !== null,
                    );
                }
            }
        }

        foreach ($addresses as $from => $address) {
            // Content of the new site keeps its address, whoever had it before.
            if (isset($taken[$from])) {
                $addresses[$from] = new OldAddress($address->path, (string) $from, $address->label);
            }
        }

        foreach ($redirects as $from => $to) {
            $from = (string) $from;

            // Nobody saw a draft at its address, and nobody sees it at the new one.
            if (! isset($addresses[$from]) && isset($hidden[$from]) && $hidden[$from] === RedirectPath::normalise($to)) {
                continue;
            }

            $addresses[$from] = new OldAddress(
                $addresses[$from]->path ?? RedirectPath::encode($from),
                $to,
                $addresses[$from]->label ?? 'redirect',
                redirected: true,
            );
        }

        return array_values($addresses);
    }
}
