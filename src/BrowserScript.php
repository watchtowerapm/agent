<?php

namespace Watchtower\Laravel;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Vite;
use Throwable;
use Watchtower\Laravel\Facades\Watchtower;
use Watchtower\Laravel\State\RequestState;

use function class_exists;
use function e;
use function is_string;
use function rtrim;
use function trim;

/**
 * The browser script's tag, printed by the `@watchtower` Blade directive in a layout's `<head>`.
 *
 * It carries the site's browser key and, when this request is being recorded, its trace ID, so a
 * page load in the panel links to the server request that rendered it. Nothing is printed without
 * a key, and a failure here never breaks the page.
 *
 * @internal
 */
final class BrowserScript
{
    public static function render(): string
    {
        try {
            $app = Container::getInstance();
            /** @var Repository $repository */
            $repository = $app->make('config');

            /** @var array{key?: string|null, url?: string|null, release?: string|null} $config */
            $config = $repository->get('watchtower.browser', []);
            $key = trim((string) ($config['key'] ?? ''));

            if ($key === '') {
                return '';
            }

            $url = rtrim(trim((string) ($config['url'] ?? '')), '/') ?: 'https://gather.watchtowers.cloud';
            $release = (string) ($config['release'] ?? '') ?: self::string($repository->get('watchtower.deployment'));

            $attributes = [
                'defer' => true,
                'crossorigin' => 'anonymous',
                'src' => $url.'/s.js',
                'data-key' => $key,
                'data-release' => $release,
                'data-trace' => self::trace($app),
                'nonce' => self::nonce(),
            ];

            $html = '';

            foreach ($attributes as $name => $value) {
                if ($value === true) {
                    $html .= ' '.$name;
                } elseif (is_string($value) && $value !== '') {
                    $html .= ' '.$name.'="'.e($value).'"';
                }
            }

            return '<script'.$html.'></script>';
        } catch (Throwable $e) {
            Watchtower::unrecoverableExceptionOccurred($e);

            return '';
        }
    }

    /**
     * Only a request that is being recorded has a trace in Watchtower to link to.
     */
    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function trace(Container $app): ?string
    {
        if (! $app->bound(Core::class)) {
            return null;
        }

        $core = $app->make(Core::class);

        if (! $core->enabled() || ! $core->sampling() || ! $core->executionState instanceof RequestState) {
            return null;
        }

        return $core->executionState->trace;
    }

    /**
     * The nonce Laravel gives Vite's tags, so a Content Security Policy that uses one allows this tag too.
     */
    private static function nonce(): ?string
    {
        // Set with Vite::useCspNonce(); the facade holds the instance the app set it on.
        return class_exists(Vite::class) ? Vite::cspNonce() : null;
    }
}
