<?php

declare(strict_types=1);

namespace AutoWashManager\Core;

use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Provider\AdminProvider;
use AutoWashManager\Core\Provider\BookingProvider;
use AutoWashManager\Core\Provider\BranchProvider;
use AutoWashManager\Core\Provider\CoreProvider;
use AutoWashManager\Core\Provider\CouponProvider;
use AutoWashManager\Core\Provider\CustomerProvider;
use AutoWashManager\Core\Provider\DashboardProvider;
use AutoWashManager\Core\Provider\VehicleProvider;
use AutoWashManager\Core\Provider\DatabaseProvider;
use AutoWashManager\Core\Provider\InventoryProvider;
use AutoWashManager\Core\Provider\LoggingProvider;
use AutoWashManager\Core\Provider\LoyaltyProvider;
use AutoWashManager\Core\Provider\PaymentProvider;
use AutoWashManager\Core\Provider\ReportingProvider;
use AutoWashManager\Core\Provider\RestProvider;
use AutoWashManager\Core\Provider\ReviewProvider;
use AutoWashManager\Core\Provider\ServiceCatalogProvider;
use AutoWashManager\Core\Provider\ServiceProviderInterface;
use AutoWashManager\Core\Provider\StaffProvider;
use AutoWashManager\Core\Provider\WashBayProvider;

/**
 * Plugin composition root.
 *
 * Owns the container, the provider list, and the two-phase startup sequence.
 * This is one of only two places in the codebase permitted to reference the
 * container directly — the other being service providers. Everything else
 * receives its dependencies through its constructor (ARCHITECTURE.md §8.4).
 *
 * A singleton, which is otherwise an anti-pattern this project avoids. It is
 * justified here and nowhere else: WordPress gives a plugin no object to attach
 * to and no lifecycle to hook construction into, and the activation and
 * deactivation callbacks are plain global functions that need a route back to
 * the container. The singleton is confined to this one class so the rest of the
 * codebase can remain injectable and testable.
 */
final class Plugin
{
    /**
     * Provider classes, in registration order.
     *
     * Order does not affect correctness — the register/boot split guarantees
     * that (see ServiceProviderInterface) — but it is kept logical so the
     * startup sequence reads clearly.
     *
     * @var list<class-string<ServiceProviderInterface>>
     */
    public const PROVIDERS = [
        LoggingProvider::class,
        CoreProvider::class,
        DatabaseProvider::class,
        BranchProvider::class,
        CustomerProvider::class,
        VehicleProvider::class,
        BookingProvider::class,
        ServiceCatalogProvider::class,
        StaffProvider::class,
        WashBayProvider::class,
        PaymentProvider::class,
        InventoryProvider::class,
        LoyaltyProvider::class,
        CouponProvider::class,
        ReviewProvider::class,
        ReportingProvider::class,
        DashboardProvider::class,
        RestProvider::class,
        AdminProvider::class,
    ];

    private static ?self $instance = null;

    private readonly Container $container;

    /**
     * Providers participating in this request.
     *
     * @var list<ServiceProviderInterface>
     */
    private array $providers = [];

    private bool $registered = false;

    private bool $booted = false;

    private function __construct(
        private readonly string $pluginFile,
    ) {
        $this->container = new Container();
    }

    /**
     * @param string $pluginFile Absolute path to the main plugin file. Required
     *                           on first call, ignored thereafter.
     */
    public static function instance(string $pluginFile = ''): self
    {
        if (null === self::$instance) {
            self::$instance = new self(
                '' !== $pluginFile ? $pluginFile : AWM_PLUGIN_FILE
            );
        }

        return self::$instance;
    }

    /**
     * Resets the singleton. Test-support only.
     *
     * @internal
     */
    public static function reset(): void
    {
        self::$instance = null;
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function file(): string
    {
        return $this->pluginFile;
    }

    public function path(): string
    {
        return plugin_dir_path($this->pluginFile);
    }

    public function url(): string
    {
        return plugin_dir_url($this->pluginFile);
    }

    public function version(): string
    {
        return AWM_VERSION;
    }

    /**
     * Phase one: instantiate providers and collect their bindings.
     *
     * Public and separately callable because activation runs before the normal
     * boot sequence and needs the container populated without hooks being
     * attached.
     *
     * Idempotent.
     */
    public function registerProviders(): void
    {
        if ($this->registered) {
            return;
        }

        $this->registerCoreBindings();

        foreach (self::PROVIDERS as $providerClass) {
            $provider = new $providerClass();

            if (!$provider->isEnabled()) {
                continue;
            }

            $this->providers[] = $provider;
            $provider->register($this->container);
        }

        $this->registered = true;
    }

    /**
     * Starts the plugin: register, then boot, then attach to WordPress.
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        add_action('plugins_loaded', function (): void {
            $this->registerProviders();

            foreach ($this->providers as $provider) {
                $provider->boot($this->container);
            }
        }, 5);

        add_action('init', [$this, 'loadTextDomain'], 1);
    }

    /**
     * Loads translations.
     *
     * Runs on `init` rather than `plugins_loaded`: since WordPress 6.7 the
     * latter is too early and triggers a `_load_textdomain_just_in_time` notice.
     */
    public function loadTextDomain(): void
    {
        load_plugin_textdomain(
            'autowash-manager',
            false,
            dirname(plugin_basename($this->pluginFile)) . '/languages'
        );
    }

    /**
     * Bindings that exist before any provider runs.
     *
     * `$wpdb` is registered as an instance because it is a WordPress global the
     * container cannot construct. Registering it here rather than referencing
     * the global inside repositories is what allows a test to substitute a fake.
     */
    private function registerCoreBindings(): void
    {
        global $wpdb;

        $this->container->instance(self::class, $this);
        $this->container->instance(\wpdb::class, $wpdb);
    }
}
