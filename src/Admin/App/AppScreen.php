<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\App;

use AutoWashManager\Core\Plugin;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;

/**
 * Mounts the SparkleWash React app (webapp/) inside wp-admin.
 *
 * Authentication is WordPress's own: the page is reachable only by a logged-in
 * user who holds MANAGE_BOOKINGS, and every REST call the app makes is checked
 * again server-side by the RestController's per-route capability. A REST nonce
 * is handed to the app so its write calls satisfy WordPress's CSRF check — the
 * app sends it back as X-WP-Nonce.
 *
 * The built assets live under webapp/dist/. Their hashed filenames are read from
 * Vite's manifest so a rebuild needs no PHP change. When the app has not been
 * built, the screen says so rather than rendering an empty root.
 */
final class AppScreen
{
    public const SLUG = 'autowash-app';

    private const HANDLE = 'awm-app';

    public function __construct(
        private readonly Plugin $plugin,
        private readonly BranchRepositoryInterface $branches,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_BOOKINGS)) {
            wp_die(
                esc_html__('You do not have permission to open the app.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        $entry = $this->manifestEntry();

        if (null === $entry) {
            printf(
                '<div class="wrap"><h1>%s</h1><div class="notice notice-warning"><p>%s</p>'
                . '<p><code>cd webapp &amp;&amp; npm install &amp;&amp; npm run build</code></p></div></div>',
                esc_html__('SparkleWash', 'autowash-manager'),
                esc_html__('The web app has not been built yet. Build it, then reload this page.', 'autowash-manager')
            );

            return;
        }

        $this->enqueue($entry);

        echo '<div class="wrap"><div id="root"></div></div>';
    }

    /**
     * Enqueues the built entry script (as an ES module) and its stylesheets, and
     * hands the app its REST base and nonce.
     *
     * @param array{file:string,css?:list<string>} $entry
     */
    private function enqueue(array $entry): void
    {
        $distUrl = trailingslashit($this->plugin->url()) . 'webapp/dist/';
        $version = $this->plugin->version();

        wp_enqueue_script(self::HANDLE, $distUrl . $entry['file'], [], $version, true);

        // Vite emits ES modules; tell WordPress to load the tag as a module.
        add_filter(
            'script_loader_tag',
            static function (string $tag, string $handle): string {
                if (self::HANDLE !== $handle) {
                    return $tag;
                }

                return str_replace('<script ', '<script type="module" ', $tag);
            },
            10,
            2
        );

        foreach ($entry['css'] ?? [] as $index => $css) {
            wp_enqueue_style(self::HANDLE . '-' . $index, $distUrl . $css, [], $version);
        }

        wp_localize_script(self::HANDLE, 'awmApp', [
            'restBase' => esc_url_raw(rest_url('autowash/v1')),
            'nonce'    => wp_create_nonce('wp_rest'),
            'currency' => $this->defaultCurrencyCode(),
        ]);
    }

    /**
     * The default branch's ISO currency code, so the app formats money in the
     * branch's actual currency rather than a hard-coded one. Falls back to an
     * empty string when no branch exists yet; the app then uses its own default.
     */
    private function defaultCurrencyCode(): string
    {
        $branch = $this->branches->findDefault();

        return null === $branch ? '' : $branch->currency()->code;
    }

    /**
     * The built entry from Vite's manifest, or null when the app is not built.
     *
     * @return array{file:string,css?:list<string>}|null
     */
    private function manifestEntry(): ?array
    {
        $path = trailingslashit($this->plugin->path()) . 'webapp/dist/.vite/manifest.json';

        if (!is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if (false === $contents) {
            return null;
        }

        /** @var array<string,array{file?:string,css?:list<string>,isEntry?:bool}> $manifest */
        $manifest = json_decode($contents, true) ?: [];

        foreach ($manifest as $chunk) {
            if (($chunk['isEntry'] ?? false) && isset($chunk['file'])) {
                return [
                    'file' => $chunk['file'],
                    'css'  => $chunk['css'] ?? [],
                ];
            }
        }

        return null;
    }
}
