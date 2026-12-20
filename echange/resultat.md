cd /var/www/html/NexusSchool-version-1.0

echo "===== SUPER ADMIN PANEL PROVIDER ====="
sed -n '1,180p' app/Providers/Filament/SuperAdminPanelProvider.php

echo "===== CENTRAL DOMAINS LOADED BY LARAVEL ====="
php artisan tinker --execute="dump(config('tenancy.central_domains'));"

echo "===== RELEVANT ENV SETTINGS (NO SECRETS) ====="
grep -nE '^(APP_ENV|APP_URL|CENTRAL_DOMAINS|TENANT_BASE_DOMAIN)=' .env

echo "===== BOOTSTRAP MIDDLEWARE ====="
sed -n '1,100p' bootstrap/app.php




CENTRAL_DOMAINS=100.86.117.84,127.0.0.1,localhost,nexusschool.com,www.nexusschool.com,nexusschool.test,www.nexusschool.test






ollama@debian:/var/www/html/NexusSchool-version-1.0$ echo "===== ENSURE CENTRAL DOMAIN ====="
find app -name 'EnsureCentralDomain.php' -exec cat {} \;

echo "===== TRUSTED HOST MIDDLEWARE ====="
find app -name 'ValidateTrustedHost.php' -exec cat {} \;

echo "===== TENANCY CONFIGURATION ====="
sed -n '1,260p' config/tenancy.php
===== ENSURE CENTRAL DOMAIN =====
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Restricts central-only interfaces to configured platform hosts.
 *
 * This is intentionally separate from ValidateTrustedHost: that middleware
 * validates hosts permitted to reach the application generally, while this
 * middleware enforces the narrower Super Admin panel boundary. getHost()
 * honors forwarded host data only after Laravel's trusted-proxy handling.
 */
class EnsureCentralDomain
{
    public function handle(Request $request, Closure $next)
    {
        $configuredDomains = config('tenancy.central_domains');

        if (! is_array($configuredDomains)) {
            abort(404);
        }

        $centralDomains = array_values(array_unique(array_filter(array_map(
            static fn (mixed $domain): ?string => is_string($domain) && filled(trim($domain))
                ? strtolower(trim($domain))
                : null,
            $configuredDomains,
        ))));

        if ($centralDomains === [] || ! in_array(strtolower($request->getHost()), $centralDomains, true)) {
            abort(404);
        }

        return $next($request);
    }
}
===== TRUSTED HOST MIDDLEWARE =====
<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Restricts production traffic to central hosts and canonical Stancl domains.
 *
 * Local development and framework tests deliberately retain Laravel's flexible
 * host handling: school-panel middleware still resolves unknown hosts
 * fail-closed, while hosts-file and test-client workflows need no allowlist.
 */
class ValidateTrustedHost
{
    public function handle(Request $request, Closure $next)
    {
        if (app()->environment(['local', 'testing'])) {
            return $next($request);
        }

        $host = $request->getHost();

        if (in_array($host, (array) config('tenancy.central_domains', []), true)) {
            return $next($request);
        }

        if (! DB::table('domains')->where('domain', $host)->exists()) {
            abort(404);
        }

        return $next($request);
    }
}
===== TENANCY CONFIGURATION =====
<?php

declare(strict_types=1);

use App\Domains\School\Models\School;
use Stancl\Tenancy\Database\Models\Domain;
use Stancl\Tenancy\TenantDatabaseManagers\MySQLDatabaseManager;
use Stancl\Tenancy\TenantDatabaseManagers\PostgreSQLDatabaseManager;
use Stancl\Tenancy\TenantDatabaseManagers\SQLiteDatabaseManager;
use Stancl\Tenancy\UUIDGenerator;

return [
    'tenant_model' => School::class,
    'id_generator' => UUIDGenerator::class,

    /**
     * Base domain used for platform-managed school hostnames. This is kept
     * separate from central_domains: the former builds tenant hosts while the
     * latter protects hosts that must never resolve to a tenant.
     */
    'tenant_base_domain' => env(
        'TENANT_BASE_DOMAIN',
        env('APP_ENV', 'production') === 'production' ? 'nexusschool.com' : 'nexusschool.test',
    ),

    /** @var list<string> */
    'reserved_subdomains' => [
        'www', 'admin', 'super-admin', 'platform', 'api', 'mail', 'docs',
        'support', 'status', 'cdn', 'app', 'auth', 'login', 'localhost',
    ],

    'domain_model' => Domain::class,

    /**
     * The list of domains hosting your central app.
     *
     * Only relevant if you're using the domain or subdomain identification middleware.
     */
    'central_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'CENTRAL_DOMAINS',
            'nexusschool.com,www.nexusschool.com,nexusschool.test,www.nexusschool.test,127.0.0.1,localhost',
        )),
    ))),

    /**
     * Tenancy bootstrappers are executed when tenancy is initialized.
     * Their responsibility is making Laravel features tenant-aware.
     *
     * To configure their behavior, see the config keys below.
     */
    /**
     * This application uses a single shared schema with an explicit
     * `school_id` discriminator on every tenant-owned table (see
     * `App\Traits\HasSchoolId` and `App\Traits\ScopedByTenant`) rather than
     * stancl's database-per-tenant model. The tenant database migrations
     * directory (`database/migrations/tenant`) is empty, so enabling the
     * DatabaseTenancyBootstrapper would switch the connection to an
     * uninitialized tenant database and crash every tenant request.
     *
     * Initializing tenancy therefore only establishes the current tenant
     * context (so `tenant()` resolves to the School), without switching the
     * database, cache or filesystem.
     */
    'bootstrappers' => [
        // DatabaseTenancyBootstrapper::class,
        // CacheTenancyBootstrapper::class,
        // FilesystemTenancyBootstrapper::class,
        // QueueTenancyBootstrapper::class,
    ],

    /**
     * Database tenancy config. Used by DatabaseTenancyBootstrapper.
     */
    'database' => [
        'central_connection' => env('DB_CONNECTION', 'central'),

        /**
         * Connection used as a "template" for the dynamically created tenant database connection.
         * Note: don't name your template connection tenant. That name is reserved by package.
         */
        'template_tenant_connection' => null,

        /**
         * Tenant database names are created like this:
         * prefix + tenant_id + suffix.
         */
        'prefix' => 'tenant',
        'suffix' => '',

        /**
         * TenantDatabaseManagers are classes that handle the creation & deletion of tenant databases.
         */
        'managers' => [
            'sqlite' => SQLiteDatabaseManager::class,
            'mysql' => MySQLDatabaseManager::class,
            'mariadb' => MySQLDatabaseManager::class,
            'pgsql' => PostgreSQLDatabaseManager::class,

        /**
         * Use this database manager for MySQL to have a DB user created for each tenant database.
         * You can customize the grants given to these users by changing the $grants property.
         */
            // 'mysql' => Stancl\Tenancy\TenantDatabaseManagers\PermissionControlledMySQLDatabaseManager::class,

        /**
         * Disable the pgsql manager above, and enable the one below if you
         * want to separate tenant DBs by schemas rather than databases.
         */
            // 'pgsql' => Stancl\Tenancy\TenantDatabaseManagers\PostgreSQLSchemaManager::class, // Separate by schema instead of database
        ],
    ],

    /**
     * Cache tenancy config. Used by CacheTenancyBootstrapper.
     *
     * This works for all Cache facade calls, cache() helper
     * calls and direct calls to injected cache stores.
     *
     * Each key in cache will have a tag applied on it. This tag is used to
     * scope the cache both when writing to it and when reading from it.
     *
     * You can clear cache selectively by specifying the tag.
     */
    'cache' => [
        'tag_base' => 'tenant', // This tag_base, followed by the tenant_id, will form a tag that will be applied on each cache call.
    ],

    /**
     * Filesystem tenancy config. Used by FilesystemTenancyBootstrapper.
     * https://tenancyforlaravel.com/docs/v3/tenancy-bootstrappers/#filesystem-tenancy-boostrapper.
     */
    'filesystem' => [
        /**
         * Each disk listed in the 'disks' array will be suffixed by the suffix_base, followed by the tenant_id.
         */
        'suffix_base' => 'tenant',
        'disks' => [
            'local',
            'public',
            // 's3',
        ],

        /**
         * Use this for local disks.
         *
         * See https://tenancyforlaravel.com/docs/v3/tenancy-bootstrappers/#filesystem-tenancy-boostrapper
         */
        'root_override' => [
            // Disks whose roots should be overridden after storage_path() is suffixed.
            'local' => '%storage_path%/app/',
            'public' => '%storage_path%/app/public/',
        ],

        /**
         * Should storage_path() be suffixed.
         *
         * Note: Disabling this will likely break local disk tenancy. Only disable this if you're using an external file storage service like S3.
         *
         * For the vast majority of applications, this feature should be enabled. But in some
         * edge cases, it can cause issues (like using Passport with Vapor - see #196), so
         * you may want to disable this if you are experiencing these edge case issues.
         */
        'suffix_storage_path' => true,

        /**
         * By default, asset() calls are made multi-tenant too. You can use global_asset() and mix()
         * for global, non-tenant-specific assets. However, you might have some issues when using
         * packages that use asset() calls inside the tenant app. To avoid such issues, you can
         * disable asset() helper tenancy and explicitly use tenant_asset() calls in places
         * where you want to use tenant-specific assets (product images, avatars, etc).
         */
        'asset_helper_tenancy' => true,
    ],

    /**
     * Redis tenancy config. Used by RedisTenancyBootstrapper.
     *
     * Note: You need phpredis to use Redis tenancy.
     *
     * Note: You don't need to use this if you're using Redis only for cache.
     * Redis tenancy is only relevant if you're making direct Redis calls,
     * either using the Redis facade or by injecting it as a dependency.
     */
    'redis' => [
        'prefix_base' => 'tenant', // Each key in Redis will be prepended by this prefix_base, followed by the tenant id.
        'prefixed_connections' => [ // Redis connections whose keys are prefixed, to separate one tenant's keys from another.
            // 'default',
        ],
    ],

    /**
     * Features are classes that provide additional functionality
     * not needed for tenancy to be bootstrapped. They are run
     * regardless of whether tenancy has been initialized.
     *
     * See the documentation page for each class to
     * understand which ones you want to enable.
     */
    'features' => [
        // Stancl\Tenancy\Features\UserImpersonation::class,
        // Stancl\Tenancy\Features\TelescopeTags::class,
        // Stancl\Tenancy\Features\UniversalRoutes::class,
        // Stancl\Tenancy\Features\TenantConfig::class, // https://tenancyforlaravel.com/docs/v3/features/tenant-config
        // Stancl\Tenancy\Features\CrossDomainRedirect::class, // https://tenancyforlaravel.com/docs/v3/features/cross-domain-redirect
        // Stancl\Tenancy\Features\ViteBundler::class,
    ],

    /**
     * Should tenancy routes be registered.
     *
     * Tenancy routes include tenant asset routes. By default, this route is
     * enabled. But it may be useful to disable them if you use external
     * storage (e.g. S3 / Dropbox) or have a custom asset controller.
     */
    'routes' => true,

    /**
     * Parameters used by the tenants:migrate command.
     */
    'migration_parameters' => [
        '--force' => true, // This needs to be true to run migrations in production.
        '--path' => [database_path('migrations/tenant')],
        '--realpath' => true,
    ],

    /**
     * Parameters used by the tenants:seed command.
     */
    'seeder_parameters' => [
        '--class' => 'DatabaseSeeder', // root seeder class
        // '--force' => true, // This needs to be true to seed tenant databases in production
    ],
];
ollama@debian:/var/www/html/NexusSchool-version-1.0$ echo "===== ENSURE CENTRAL DOMAIN ====="
find app -name 'EnsureCentralDomain.php' -exec cat {} \;

echo "===== TRUSTED HOST MIDDLEWARE ====="
find app -name 'ValidateTrustedHost.php' -exec cat {} \;

echo "===== TENANCY CONFIGURATION ====="
sed -n '1,260p' config/tenancy.php^C
ollama@debian:/var/www/html/NexusSchool-version-1.0$ 
echo "===== CENTRAL DOMAIN REFERENCES ====="
grep -RInE "central_domains|central_domain|TENANT_BASE_DOMAIN|EnsureCentralDomain|ValidateTrustedHost" \
    app config bootstrap routes \
    --exclude-dir=vendor 2>/dev/null
===== CENTRAL DOMAIN REFERENCES =====
app/Http/Middleware/ValidateTrustedHost.php:18:class ValidateTrustedHost
app/Http/Middleware/ValidateTrustedHost.php:28:        if (in_array($host, (array) config('tenancy.central_domains', []), true)) {
app/Http/Middleware/InitializeTenancyForPanel.php:35:        if (in_array($host, (array) config('tenancy.central_domains', []), true)) {
app/Http/Middleware/InitializeTenancyForSchoolSetup.php:28:        if (in_array($host, (array) config('tenancy.central_domains', []), true)) {
app/Http/Middleware/EnsureCentralDomain.php:13: * This is intentionally separate from ValidateTrustedHost: that middleware
app/Http/Middleware/EnsureCentralDomain.php:18:class EnsureCentralDomain
app/Http/Middleware/EnsureCentralDomain.php:22:        $configuredDomains = config('tenancy.central_domains');
app/Domains/School/Services/SchoolService.php:222:            throw new \LogicException('TENANT_BASE_DOMAIN must be a valid DNS domain.');
app/Providers/Filament/SuperAdminPanelProvider.php:60:                \App\Http\Middleware\EnsureCentralDomain::class,
config/tenancy.php:18:     * separate from central_domains: the former builds tenant hosts while the
config/tenancy.php:22:        'TENANT_BASE_DOMAIN',
config/tenancy.php:39:    'central_domains' => array_values(array_filter(array_map(
bootstrap/app.php:37:        $middleware->append(\App\Http\Middleware\ValidateTrustedHost::class);
routes/web.php:7:use App\Http\Middleware\EnsureCentralDomain;
routes/web.php:19:Route::middleware(['web', EnsureCentralDomain::class, 'auth'])
routes/web.php:23:Route::middleware(['web', EnsureCentralDomain::class, 'auth'])
ollama@debian:/var/www/html/NexusSchool-version-1.0$ 
echo "===== FILAMENT PROVIDERS ====="
find app/Providers/Filament -maxdepth 2 -type f -name '*.php' -print
===== FILAMENT PROVIDERS =====
app/Providers/Filament/StudentPanelProvider.php
app/Providers/Filament/SecretaryPanelProvider.php
app/Providers/Filament/SuperAdminPanelProvider.php
app/Providers/Filament/AccountantPanelProvider.php
app/Providers/Filament/SchoolAdminPanelProvider.php
app/Providers/Filament/ParentPanelProvider.php
app/Providers/Filament/DirectorPanelProvider.php
app/Providers/Filament/TeacherPanelProvider.php
ollama@debian:/var/www/html/NexusSchool-version-1.0$ 
