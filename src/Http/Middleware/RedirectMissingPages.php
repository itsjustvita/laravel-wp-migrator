<?php

declare(strict_types=1);

namespace ItsJustVita\WpMigrator\Http\Middleware;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use ItsJustVita\WpMigrator\Models\Redirect;
use ItsJustVita\WpMigrator\Redirects\RedirectPath;
use Symfony\Component\HttpFoundation\Response;

/**
 * Answers requests for old URLs with their redirect. Register it as global
 * middleware, so it also sees requests no route matches.
 *
 * Paths are only looked up once the application answered with 404, first with
 * the query string, as in /product.php?id=12, then without. Query URLs such
 * as /?p=12, or /blog/?p=12 of a site that lived in /blog, hit a page that may
 * exist, so they are looked up before the request is handled.
 */
class RedirectMissingPages
{
    private const array QUERY_KEYS = ['p', 'page_id', 'attachment_id', 'cat', 'tag', 'author'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return $next($request);
        }

        $path = '/'.ltrim($request->path(), '/');
        $query = $request->server->getString('QUERY_STRING');

        if ($query !== '' && ($path === '/' || Arr::hasAny($request->query(), self::QUERY_KEYS))) {
            $redirect = $this->find($path.'?'.$query);

            if ($redirect !== null) {
                return $this->redirect($redirect, []);
            }

            foreach (self::QUERY_KEYS as $key) {
                $value = $request->query($key);

                if (! is_string($value) || $value === '') {
                    continue;
                }

                $redirect = $this->find($path.'?'.$key.'='.$value);

                if ($redirect !== null) {
                    return $this->redirect($redirect, Arr::except($request->query(), $key));
                }
            }
        }

        $response = $next($request);

        if ($response->getStatusCode() !== 404) {
            return $response;
        }

        $redirect = $query === '' ? null : $this->find($path.'?'.$query);

        if ($redirect !== null) {
            return $this->redirect($redirect, []);
        }

        $redirect = $this->find($path);

        return $redirect === null ? $response : $this->redirect($redirect, $request->query());
    }

    private function find(string $path): ?Redirect
    {
        try {
            return Redirect::query()->where('from_path', RedirectPath::normalise($path))->first();
        } catch (QueryException) {
            // Without the redirects table the application keeps its 404 page.
            return null;
        }
    }

    /**
     * @param  array<array-key, mixed>  $query  what of the query string goes along
     */
    private function redirect(Redirect $redirect, array $query): RedirectResponse
    {
        $redirect->increment('hits', 1, ['last_hit_at' => now()]);

        $target = Str::before($redirect->to_path, '#');
        $fragment = substr($redirect->to_path, strlen($target));

        if ($query !== [] && ! str_contains($target, '?')) {
            $target .= '?'.http_build_query($query);
        }

        return new RedirectResponse(url($target).$fragment, $redirect->status_code);
    }
}
