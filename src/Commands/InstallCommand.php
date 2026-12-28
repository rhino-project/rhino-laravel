<?php

namespace Rhino\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Rhino\Support\SkillInstaller;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\note;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

class InstallCommand extends Command
{
    protected $signature = 'rhino:install';

    protected $description = 'Install and configure Rhino for your Laravel application';

    protected $stubPath;

    public function handle()
    {
        $this->newLine();
        note('+ Rhino :: Install :: Let\'s build something great +');
        $this->newLine();

        $features = multiselect(
            label: 'Which features would you like to configure?',
            options: [
                'publish' => 'Publish config & routes',
                'multi_tenant' => 'Multi-tenant support (Organizations, Roles)',
                'audit_trail' => 'Audit trail (change logging)',
            ],
            default: ['publish'],
            required: true,
        );

        $testFramework = select(
            label: 'Which test framework do you use?',
            options: [
                'pest' => 'Pest',
                'phpunit' => 'PHPUnit',
            ],
            default: 'pest',
        );

        $identifierColumn = 'id';
        $roles = ['admin'];

        if (in_array('multi_tenant', $features)) {
            $identifierColumn = text(
                label: 'What column should be used to identify organizations?',
                placeholder: 'id',
                default: 'id',
                hint: 'Common options: id, slug, uuid',
            );

            $rolesInput = text(
                label: 'What roles should your app have?',
                placeholder: 'admin, editor, viewer',
                default: 'admin, editor, viewer',
                hint: 'Comma-separated list of role slugs. "admin" is always included.',
            );

            $roles = array_unique(array_merge(
                ['admin'],
                array_filter(array_map('trim', explode(',', $rolesInput)))
            ));
        }

        $this->newLine();

        if (in_array('publish', $features)) {
            $this->publishConfig($testFramework);
            $this->publishRoutes();
        }

        if (in_array('multi_tenant', $features)) {
            if (!$this->ensureSanctumInstalled()) {
                warning('Skipping multi-tenant setup: Sanctum is required.');
            } else {
                $this->stubPath = __DIR__ . '/../../stubs/multi-tenant';
                $this->installMultiTenant($identifierColumn, $roles);
            }
        }

        if ($this->needsSingleTenantSetup($features)) {
            if (!$this->ensureSanctumInstalled()) {
                warning('Skipping login setup: Sanctum is required.');
            } else {
                $this->installSingleTenant();
            }
        }

        if (in_array('audit_trail', $features)) {
            $this->installAuditTrail();
        }

        // Always create .rhino directory for Blueprint support
        $this->installBlueprintDirectory();

        $this->newLine();

        $this->runPostInstallSteps($features);

        $this->installAiSkill();

        $this->newLine();
        info('Rhino installed successfully!');
        $this->newLine();

        $this->printNextSteps($features);

        return 0;
    }

    // ------------------------------------------------------------------
    // Sanctum
    // ------------------------------------------------------------------

    protected function ensureSanctumInstalled(): bool
    {
        if (class_exists(\Laravel\Sanctum\SanctumServiceProvider::class)) {
            $this->publishSanctumMigrations();
            return true;
        }

        $installSanctum = confirm(
            label: 'Laravel Sanctum is required for API authentication but is not installed. Install it now?',
            default: true,
        );

        if (!$installSanctum) {
            warning('Sanctum is required. Please run: composer require laravel/sanctum');
            return false;
        }

        $process = new \Symfony\Component\Process\Process(
            ['composer', 'require', 'laravel/sanctum'],
            base_path()
        );
        $process->setTimeout(300);

        $this->components->task('Installing Laravel Sanctum', function () use ($process) {
            $process->run();

            return $process->isSuccessful() ?: false;
        });

        if (!$process->isSuccessful()) {
            warning('Failed to install Sanctum: ' . $process->getErrorOutput());
            warning('Please run manually: composer require laravel/sanctum');
            return false;
        }

        // Refresh the Composer autoloader so newly installed classes are available
        // in the current process (composer ran as a subprocess).
        $this->refreshAutoloader();

        $this->publishSanctumMigrations();

        return true;
    }

    protected function publishSanctumMigrations(): void
    {
        $this->components->task('Publishing Sanctum migrations', function () {
            // Each publish gets a new timestamp, so publishing again would
            // create the same table twice.
            if (!empty(glob(database_path('migrations/*_create_personal_access_tokens_table.php')))) {
                return;
            }

            $this->callSilently('vendor:publish', [
                '--provider' => 'Laravel\Sanctum\SanctumServiceProvider',
                '--tag' => 'sanctum-migrations',
            ]);
        });
    }

    protected function refreshAutoloader(): void
    {
        $loader = require base_path('vendor/autoload.php');

        $composerDir = base_path('vendor/composer');

        $classMap = require "$composerDir/autoload_classmap.php";
        $loader->addClassMap($classMap);

        $psr4 = require "$composerDir/autoload_psr4.php";
        foreach ($psr4 as $namespace => $paths) {
            $loader->setPsr4($namespace, $paths);
        }
    }

    // ------------------------------------------------------------------
    // Publish
    // ------------------------------------------------------------------

    protected function publishConfig(string $testFramework = 'pest'): void
    {
        $this->components->task('Publishing config', function () use ($testFramework) {
            $this->callSilently('vendor:publish', [
                '--provider' => 'Rhino\GlobalControllerServiceProvider',
                '--tag' => 'config',
            ]);

            // Set the chosen test framework in config
            $configPath = config_path('rhino.php');
            if (File::exists($configPath)) {
                $content = File::get($configPath);
                $content = str_replace(
                    "'test_framework' => 'pest'",
                    "'test_framework' => '{$testFramework}'",
                    $content
                );
                File::put($configPath, $content);
            }
        });
    }

    protected function publishRoutes(): void
    {
        $this->components->task('Publishing routes', function () {
            $this->callSilently('vendor:publish', [
                '--provider' => 'Rhino\GlobalControllerServiceProvider',
                '--tag' => 'routes',
            ]);
        });

        // An existing routes/api.php (from `php artisan install:api`, say) is
        // kept, which leaves the app without Rhino's routes.
        $routesPath = base_path('routes/api.php');
        if (File::exists($routesPath) && !str_contains(File::get($routesPath), 'GlobalController')) {
            warning('routes/api.php already exists and was kept, so Rhino\'s routes are not registered.');
            $this->line('  <fg=gray>Replace it: php artisan vendor:publish --provider="Rhino\GlobalControllerServiceProvider" --tag=routes --force</>');
        }
    }

    // ------------------------------------------------------------------
    // Single tenant
    // ------------------------------------------------------------------

    /**
     * Whether to set up login and permissions without organizations.
     *
     * An app that already has a tenant group keeps its setup: choosing only
     * "Publish config & routes" there must not turn it into a single-tenant app.
     */
    protected function needsSingleTenantSetup(array $features): bool
    {
        return in_array('publish', $features)
            && !in_array('multi_tenant', $features)
            && !config('rhino.route_groups.tenant');
    }

    /**
     * Without organizations there are no user_roles: permissions live on
     * users.permissions, and the 'default' group of the published config
     * already serves every registered model.
     */
    protected function installSingleTenant(): void
    {
        $this->components->task('Creating permissions migration', fn () => $this->createUserPermissionsMigration());
        $this->components->task('Updating User model', fn () => $this->updateSingleTenantUserModel());
    }

    protected function createUserPermissionsMigration(): void
    {
        $migrationsPath = database_path('migrations');

        if (!empty(glob($migrationsPath . '/*_add_permissions_to_users_table.php'))) {
            return;
        }

        File::ensureDirectoryExists($migrationsPath);

        File::copy(
            __DIR__ . '/../../stubs/single-tenant/migrations/add_permissions_to_users_table.php.stub',
            $migrationsPath . '/' . now()->format('Y_m_d_His') . '_add_permissions_to_users_table.php'
        );
    }

    protected function updateSingleTenantUserModel(): void
    {
        $userModelPath = app_path('Models/User.php');

        if (!File::exists($userModelPath)) {
            return;
        }

        $content = $this->addUserTrait(File::get($userModelPath), 'Laravel\Sanctum\HasApiTokens');
        $content = $this->addUserTrait($content, 'Rhino\Traits\HasPermissions');

        // 'permissions' is cast but never made fillable: a client must not be
        // able to grant itself permissions through mass assignment.
        if (!preg_match("/'permissions'\s*=>/", $content)) {
            $content = preg_replace(
                '/(function casts\(\)[^{]*\{\s*return \[|\$casts\s*=\s*\[)/',
                "$1\n            'permissions' => 'array',",
                $content,
                1
            );
        }

        File::put($userModelPath, $content);
    }

    // ------------------------------------------------------------------
    // Multi-tenant
    // ------------------------------------------------------------------

    protected function installMultiTenant(string $identifierColumn, array $roles = ['admin']): void
    {
        $this->components->task('Creating migrations', fn () => $this->createMigrations());
        $this->components->task('Creating models', fn () => $this->createModels($roles));
        $this->components->task('Creating factories', fn () => $this->createFactories());
        $this->components->task('Creating policies', fn () => $this->createPolicies());
        $this->components->task('Updating routes', fn () => $this->updateRoutes());
        $this->components->task('Creating middleware', fn () => $this->createMiddleware());
        $this->components->task('Updating config', fn () => $this->updateConfig($identifierColumn));
        $this->components->task('Updating User model', fn () => $this->updateUserModel());
        $this->components->task('Updating AppServiceProvider', fn () => $this->updateAppServiceProvider());
        $this->components->task('Creating seeders', fn () => $this->createSeeders($roles));
    }

    protected function createMigrations(): void
    {
        $migrationsPath = database_path('migrations');
        $timestamp = now()->format('Y_m_d_His');

        File::ensureDirectoryExists($migrationsPath);

        File::copy(
            $this->stubPath . '/migrations/create_organizations_table.php.stub',
            $migrationsPath . "/{$timestamp}_00_create_organizations_table.php"
        );

        File::copy(
            $this->stubPath . '/migrations/create_roles_table.php.stub',
            $migrationsPath . "/{$timestamp}_01_create_roles_table.php"
        );

        File::copy(
            $this->stubPath . '/migrations/create_user_roles_table.php.stub',
            $migrationsPath . "/{$timestamp}_02_create_user_roles_table.php"
        );

        File::copy(
            $this->stubPath . '/migrations/create_org_role_permissions_table.php.stub',
            $migrationsPath . "/{$timestamp}_03_create_org_role_permissions_table.php"
        );

        File::copy(
            __DIR__ . '/../../database/migrations/2026_01_21_134921_create_organization_invitations_table.php',
            $migrationsPath . "/{$timestamp}_04_create_organization_invitations_table.php"
        );
    }

    protected function createModels(array $roles = ['admin']): void
    {
        $modelsPath = app_path('Models');

        File::ensureDirectoryExists($modelsPath);

        File::copy(
            $this->stubPath . '/models/Organization.php.stub',
            $modelsPath . '/Organization.php'
        );

        // Role model with dynamic $roles array
        $roleStub = File::get($this->stubPath . '/models/Role.php.stub');
        $rolesPhp = "[\n" . implode("\n", array_map(fn ($r) => "        '{$r}',", $roles)) . "\n    ]";
        $roleContent = str_replace('{{ roles }}', $rolesPhp, $roleStub);
        File::put($modelsPath . '/Role.php', $roleContent);

        File::copy(
            $this->stubPath . '/models/UserRole.php.stub',
            $modelsPath . '/UserRole.php'
        );

        File::copy(
            $this->stubPath . '/models/OrgRolePermission.php.stub',
            $modelsPath . '/OrgRolePermission.php'
        );
    }

    protected function createFactories(): void
    {
        $factoriesPath = database_path('factories');

        File::ensureDirectoryExists($factoriesPath);

        File::copy(
            $this->stubPath . '/factories/OrganizationFactory.php.stub',
            $factoriesPath . '/OrganizationFactory.php'
        );

        File::copy(
            $this->stubPath . '/factories/RoleFactory.php.stub',
            $factoriesPath . '/RoleFactory.php'
        );

        File::copy(
            $this->stubPath . '/factories/UserRoleFactory.php.stub',
            $factoriesPath . '/UserRoleFactory.php'
        );
    }

    protected function createPolicies(): void
    {
        $policiesPath = app_path('Policies');

        File::ensureDirectoryExists($policiesPath);

        File::copy(
            $this->stubPath . '/policies/OrganizationPolicy.php.stub',
            $policiesPath . '/OrganizationPolicy.php'
        );

        File::copy(
            $this->stubPath . '/policies/RolePolicy.php.stub',
            $policiesPath . '/RolePolicy.php'
        );

        File::copy(
            $this->stubPath . '/policies/UserPolicy.php.stub',
            $policiesPath . '/UserPolicy.php'
        );
    }

    protected function updateRoutes(): void
    {
        $apiRoutesPath = base_path('routes/api.php');

        File::ensureDirectoryExists(dirname($apiRoutesPath));

        // The same file `vendor:publish --tag=routes` gives, so the wizard can
        // never fall behind the package's routes.
        File::copy(__DIR__ . '/../../routes/api.php', $apiRoutesPath);
    }

    protected function createMiddleware(): void
    {
        $middlewarePath = app_path('Http/Middleware');
        $packageMiddlewarePath = __DIR__ . '/../Http/Middleware';

        File::ensureDirectoryExists($middlewarePath);

        $packageContent = File::get($packageMiddlewarePath . '/ResolveOrganizationFromRoute.php');
        $appContent = str_replace(
            'namespace Rhino\Http\Middleware;',
            'namespace App\Http\Middleware;',
            $packageContent
        );
        File::put($middlewarePath . '/ResolveOrganizationFromRoute.php', $appContent);
    }

    protected function updateConfig(string $identifierColumn): void
    {
        $configPath = config_path('rhino.php');

        if (!File::exists($configPath)) {
            return;
        }

        $config = require $configPath;

        // Merge, don't replace: any other key the app added to this block must
        // survive re-serialization rather than being dropped on the next install.
        $config['multi_tenant'] = array_merge(
            $config['multi_tenant'] ?? [],
            ['organization_identifier_column' => $identifierColumn],
        );

        // route_groups IS replaced: enabling multi-tenancy makes the tenant group
        // authoritative, and keeping a pre-existing empty-prefix group serving
        // '*' would leave every model exposed on an unscoped, org-less route.
        // Groups the app needs alongside it (an admin group, say) are re-added by
        // hand after install.
        $config['route_groups'] = [
            'tenant' => [
                'prefix' => '{organization}',
                'middleware' => ['Rhino\Http\Middleware\ResolveOrganizationFromRoute'],
                'models' => '*',
            ],
        ];

        $config['models']['organizations'] = \App\Models\Organization::class;
        $config['models']['roles'] = \App\Models\Role::class;

        $configContent = "<?php\n\nreturn " . $this->arrayToShortSyntax($config) . ";\n";
        File::put($configPath, $configContent);
    }

    protected function updateUserModel(): void
    {
        $userModelPath = app_path('Models/User.php');

        if (!File::exists($userModelPath)) {
            return;
        }

        $userModelContent = File::get($userModelPath);

        if (strpos($userModelContent, 'function organizations()') !== false) {
            return;
        }

        $relationshipsStub = File::get($this->stubPath . '/user-relationships.php.stub');

        // Step 1: Add the traits (and their imports)
        $userModelContent = $this->addUserTrait($userModelContent, 'Laravel\Sanctum\HasApiTokens');
        $userModelContent = $this->addUserTrait($userModelContent, 'Rhino\Traits\HasPermissions');

        // Step 2: Add "implements HasRoleBasedValidation" to class declaration
        $userModelContent = preg_replace(
            '/(class User extends Authenticatable)(?!\s+implements)/',
            '$1 implements HasRoleBasedValidation',
            $userModelContent
        );

        // Step 3: Add namespace imports
        if (strpos($userModelContent, 'use App\Models\Organization') === false) {
            $userModelContent = str_replace(
                'namespace App\Models;',
                "namespace App\Models;\n\nuse App\Models\Organization;\nuse App\Models\Role;",
                $userModelContent
            );
        }

        if (strpos($userModelContent, 'Rhino\Contracts\HasRoleBasedValidation') === false) {
            $userModelContent = str_replace(
                'namespace App\Models;',
                "namespace App\Models;\n\nuse Rhino\Contracts\HasRoleBasedValidation;",
                $userModelContent
            );
        }

        // Step 4: Append relationship methods
        $userModelContent = preg_replace(
            '/(\n\})$/',
            "\n" . $relationshipsStub . '$1',
            $userModelContent
        );

        File::put($userModelPath, $userModelContent);
    }

    /**
     * Use a trait in the User class and import it. A trait the class already
     * uses is left alone.
     */
    protected function addUserTrait(string $content, string $trait): string
    {
        $name = class_basename($trait);

        // An indented `use` is a trait; an import starts at the line's edge.
        if (!preg_match('/^[ \t]+use\s[^;]*\b' . $name . '\b/m', $content)) {
            $content = preg_replace('/^([ \t]+use\s+HasFactory\b[^;{]*)/m', '$1, ' . $name, $content, 1, $added);

            // No `use HasFactory` to extend: give the class its own line.
            if (!$added) {
                $content = preg_replace('/(\bclass User\b[^{]*\{)/', "$1\n    use {$name};\n", $content, 1);
            }
        }

        if (!str_contains($content, "use {$trait};")) {
            $content = str_replace('namespace App\Models;', "namespace App\Models;\n\nuse {$trait};", $content);
        }

        return $content;
    }

    protected function updateAppServiceProvider(): void
    {
        $providerPath = app_path('Providers/AppServiceProvider.php');

        if (!File::exists($providerPath)) {
            return;
        }

        $content = File::get($providerPath);

        // Skip if already configured
        if (strpos($content, 'guessPolicyNamesUsing') !== false) {
            return;
        }

        // Add Gate import if not present
        if (strpos($content, 'use Illuminate\Support\Facades\Gate') === false) {
            $content = str_replace(
                'use Illuminate\Support\ServiceProvider;',
                "use Illuminate\Support\Facades\Gate;\nuse Illuminate\Support\ServiceProvider;",
                $content
            );
        }

        // Add the policy discovery to the boot() method
        $policyDiscovery = "\n        Gate::guessPolicyNamesUsing(function (\$modelClass) {\n"
            . "            return 'App\\\\Policies\\\\' . class_basename(\$modelClass) . 'Policy';\n"
            . "        });\n";

        $content = preg_replace_callback(
            '/(public function boot\(\)(?::\s*void)?\s*\{)/',
            function ($matches) use ($policyDiscovery) {
                return $matches[1] . $policyDiscovery;
            },
            $content
        );

        File::put($providerPath, $content);
    }

    protected function createSeeders(array $roles = ['admin']): void
    {
        $seedersPath = database_path('seeders');

        File::ensureDirectoryExists($seedersPath);

        // Generate RoleSeeder with all roles
        $this->generateRoleSeeder($seedersPath, $roles);

        File::copy(
            $this->stubPath . '/seeders/OrganizationSeeder.php.stub',
            $seedersPath . '/OrganizationSeeder.php'
        );

        File::copy(
            $this->stubPath . '/seeders/UserRoleSeeder.php.stub',
            $seedersPath . '/UserRoleSeeder.php'
        );

        $this->updateDatabaseSeeder();
    }

    protected function generateRoleSeeder(string $seedersPath, array $roles): void
    {
        $seedLines = [];

        foreach ($roles as $role) {
            $name = ucfirst($role);
            $description = match ($role) {
                'admin' => 'Administrator role with full access',
                'editor' => 'Editor role with create, read, and update access',
                'viewer' => 'Viewer role with read-only access',
                'writer' => 'Writer role with create and edit access',
                default => ucfirst($role) . ' role',
            };

            $seedLines[] = "        Role::firstOrCreate(\n"
                . "            ['slug' => '{$role}'],\n"
                . "            [\n"
                . "                'name' => '{$name}',\n"
                . "                'description' => '{$description}',\n"
                . "            ]\n"
                . "        );";
        }

        $content = "<?php\n\nnamespace Database\\Seeders;\n\n"
            . "use App\\Models\\Role;\n"
            . "use Illuminate\\Database\\Seeder;\n\n"
            . "class RoleSeeder extends Seeder\n{\n"
            . "    /**\n     * Run the database seeds.\n     */\n"
            . "    public function run(): void\n    {\n"
            . implode("\n\n", $seedLines) . "\n"
            . "    }\n}\n";

        File::put($seedersPath . '/RoleSeeder.php', $content);
    }

    protected function updateDatabaseSeeder(): void
    {
        $databaseSeederPath = database_path('seeders/DatabaseSeeder.php');

        if (!File::exists($databaseSeederPath)) {
            return;
        }

        $databaseSeederContent = File::get($databaseSeederPath);

        if (
            strpos($databaseSeederContent, 'RoleSeeder') !== false &&
            strpos($databaseSeederContent, 'OrganizationSeeder') !== false &&
            strpos($databaseSeederContent, 'UserRoleSeeder') !== false
        ) {
            return;
        }

        if (preg_match('/(public function run\(\): void\s*\{[^}]*?)(\s*\})/s', $databaseSeederContent, $matches)) {
            $beforeClosingBrace = $matches[1];
            $closingBrace = $matches[2];

            $seedersCall = "\n        \$this->call([\n            RoleSeeder::class,\n            OrganizationSeeder::class,\n            UserRoleSeeder::class,\n        ]);";

            $databaseSeederContent = str_replace(
                $matches[0],
                $beforeClosingBrace . $seedersCall . $closingBrace,
                $databaseSeederContent
            );
        } else {
            $databaseSeederContent = preg_replace(
                '/(public function run\(\): void\s*\{[^}]*)(\})/s',
                '$1' . "\n        \$this->call([\n            RoleSeeder::class,\n            OrganizationSeeder::class,\n            UserRoleSeeder::class,\n        ]);\n" . '$2',
                $databaseSeederContent
            );
        }

        File::put($databaseSeederPath, $databaseSeederContent);
    }

    // ------------------------------------------------------------------
    // Blueprint directory
    // ------------------------------------------------------------------

    protected function installBlueprintDirectory(): void
    {
        $rhinoDir = base_path('.rhino');
        $blueprintsDir = $rhinoDir . '/blueprints';
        $blueprintMd = $rhinoDir . '/BLUEPRINT.md';
        $stubPath = __DIR__ . '/../../stubs/blueprint/BLUEPRINT.md.stub';

        $this->components->task('Creating .rhino directory', function () use ($rhinoDir, $blueprintsDir) {
            File::ensureDirectoryExists($blueprintsDir);
        });

        if (!File::exists($blueprintMd) && File::exists($stubPath)) {
            $this->components->task('Publishing BLUEPRINT.md (AI guide)', function () use ($blueprintMd, $stubPath) {
                File::copy($stubPath, $blueprintMd);
            });
        }
    }

    // ------------------------------------------------------------------
    // Audit trail
    // ------------------------------------------------------------------

    protected function installAuditTrail(): void
    {
        $this->components->task('Creating audit trail migration', function () {
            $stubPath = __DIR__ . '/../../stubs/audit-trail/migrations/create_audit_logs_table.php.stub';
            $migrationsPath = database_path('migrations');
            $timestamp = now()->format('Y_m_d_His');

            $existingMigrations = glob($migrationsPath . '/*_create_audit_logs_table.php');
            if (!empty($existingMigrations)) {
                return;
            }

            File::copy(
                $stubPath,
                $migrationsPath . "/{$timestamp}_create_audit_logs_table.php"
            );
        });
    }

    // ------------------------------------------------------------------
    // Post-install steps
    // ------------------------------------------------------------------

    protected function runPostInstallSteps(array $features): void
    {
        $multiTenant = in_array('multi_tenant', $features);
        $singleTenant = $this->needsSingleTenantSetup($features);
        $hasMigrations = $multiTenant || $singleTenant || in_array('audit_trail', $features);

        if ($hasMigrations) {
            $runMigrate = confirm(
                label: 'Would you like to run migrations now?',
                default: true,
            );

            if ($runMigrate) {
                $this->components->task('Running migrations', function () {
                    $this->callSilently('migrate');
                });
            }
        }

        if ($multiTenant) {
            $runSeed = confirm(
                label: 'Would you like to seed the database? (Roles, Organizations, UserRoles)',
                default: true,
            );

            if ($runSeed) {
                $this->components->task('Seeding database', function () {
                    $this->callSilently('db:seed');
                });
            }
        }

        if ($multiTenant || $singleTenant) {
            $configureBootstrap = confirm(
                label: 'Would you like to configure bootstrap/app.php? (API routes, middleware, exception handlers)',
                default: true,
            );

            if ($configureBootstrap) {
                $this->components->task('Configuring bootstrap/app.php', function () use ($multiTenant) {
                    $this->overwriteBootstrapApp($multiTenant);
                });
            }
        }
    }

    protected function overwriteBootstrapApp(bool $multiTenant = true): void
    {
        $bootstrapPath = base_path('bootstrap/app.php');

        $apiMiddleware = $multiTenant
            ? "\$middleware->api(append: [\n"
                . "            \\Rhino\\Http\\Middleware\\ResolveOrganizationFromRoute::class,\n"
                . '        ]);'
            : '//';

        $stubPath = $this->stubPath ?? __DIR__ . '/../../stubs/multi-tenant';
        $stub = File::get($stubPath . '/bootstrap/app.php.stub');
        $content = str_replace('{{ apiMiddleware }}', $apiMiddleware, $stub);

        File::put($bootstrapPath, $content);
    }

    // ------------------------------------------------------------------
    // Next steps (remaining manual steps)
    // ------------------------------------------------------------------

    protected function printNextSteps(array $features): void
    {
        $this->components->info('Remaining steps:');
        $this->newLine();

        $step = 1;

        if (in_array('audit_trail', $features)) {
            $this->line("  <fg=yellow>{$step}.</> Add <fg=white>HasAuditTrail</> trait to your models:");
            $this->line('     <fg=gray>use Rhino\Traits\HasAuditTrail;</>');
            $step++;
        }

        $this->line("  <fg=yellow>{$step}.</> Create blueprint YAML files in <fg=white>.rhino/blueprints/</>");
        $this->line('     <fg=gray>See .rhino/BLUEPRINT.md for the complete format guide</>');
        $step++;
        $this->line("  <fg=yellow>{$step}.</> Generate code: <fg=white>php artisan rhino:blueprint</>");

        $this->newLine();
    }

    // ------------------------------------------------------------------
    // AI Skill
    // ------------------------------------------------------------------

    protected function installAiSkill(): void
    {
        $this->newLine();

        $wanted = confirm(
            label: 'Install the Rhino AI skill in this project?',
            default: true,
            hint: 'It guides your AI assistant from planning to a tested app',
        );

        if (! $wanted) {
            return;
        }

        $tools = multiselect(
            label: 'Which AI tools do you use?',
            options: [
                'claude' => 'Claude Code (.claude/skills/rhino)',
                'agents' => 'Cursor, Codex and others (.agents/skills/rhino)',
            ],
            default: ['claude'],
        );

        if ($tools === []) {
            return;
        }

        try {
            $directories = app(SkillInstaller::class)->install(base_path(), $tools);
        } catch (\Throwable $e) {
            warning("Could not download the Rhino skill: {$e->getMessage()}");
            $this->line('  <fg=gray>Everything else is installed. Get the skill at https://rhino-project.org</>');

            return;
        }

        info('Rhino skill installed in ' . implode(' and ', $directories));
        $this->line('  <fg=gray>Open your AI assistant here and type /rhino (in Codex, $rhino)</>');
    }

    protected function arrayToShortSyntax(array $array, int $depth = 1): string
    {
        $indent = str_repeat('    ', $depth);
        $closingIndent = str_repeat('    ', $depth - 1);
        $lines = [];

        $isAssoc = array_keys($array) !== range(0, count($array) - 1);

        foreach ($array as $key => $value) {
            $exportedValue = match (true) {
                is_array($value) => $this->arrayToShortSyntax($value, $depth + 1),
                is_bool($value) => $value ? 'true' : 'false',
                is_null($value) => 'null',
                is_int($value) || is_float($value) => (string) $value,
                is_string($value) && preg_match('/^[A-Z][A-Za-z0-9]*(\\\\[A-Z][A-Za-z0-9]*)+$/', $value) => '\\' . $value . '::class',
                default => "'" . addslashes((string) $value) . "'",
            };

            if ($isAssoc) {
                $exportedKey = is_int($key) ? $key : "'" . addslashes($key) . "'";
                $lines[] = "{$indent}{$exportedKey} => {$exportedValue},";
            } else {
                $lines[] = "{$indent}{$exportedValue},";
            }
        }

        if (empty($lines)) {
            return '[]';
        }

        return "[\n" . implode("\n", $lines) . "\n{$closingIndent}]";
    }
}
