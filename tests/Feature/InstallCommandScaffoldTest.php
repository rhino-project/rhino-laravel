<?php

namespace Rhino\Tests\Feature;

use App\Models\Organization;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Rhino\Commands\InstallCommand;
use Rhino\Policies\ResourcePolicy;
use Rhino\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * What a fresh `rhino:install` generates has to be safe and working as it is:
 * these tests run the generated files instead of only checking they exist.
 */
class InstallCommandScaffoldTest extends TestCase
{
    protected InstallCommand $command;

    protected BufferedOutput $buffer;

    protected string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/rhino_scaffold_' . uniqid();
        File::ensureDirectoryExists($this->tempDir . '/app/Models');
        File::ensureDirectoryExists($this->tempDir . '/database/migrations');
        File::ensureDirectoryExists($this->tempDir . '/bootstrap');
        File::ensureDirectoryExists($this->tempDir . '/routes');

        $this->app->setBasePath($this->tempDir);
        $this->app->useDatabasePath($this->tempDir . '/database');
        $this->app->bind('path', fn () => $this->tempDir . '/app');

        // vendor:publish needs a running console application, which a command
        // built by hand does not have.
        $this->command = new class extends InstallCommand {
            public function callSilently($command, array $arguments = [])
            {
                return 0;
            }
        };
        $this->command->setLaravel($this->app);
        $this->buffer = new BufferedOutput();
        $output = new \Illuminate\Console\OutputStyle(new ArrayInput([]), $this->buffer);
        $this->command->setOutput($output);
        (new \ReflectionProperty($this->command, 'components'))
            ->setValue($this->command, new \Illuminate\Console\View\Components\Factory($output));
        (new \ReflectionProperty($this->command, 'stubPath'))
            ->setValue($this->command, realpath(__DIR__ . '/../../stubs/multi-tenant'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    protected function invoke(string $method, mixed ...$args): mixed
    {
        return (new ReflectionMethod(InstallCommand::class, $method))->invoke($this->command, ...$args);
    }

    /**
     * Load a generated policy under a namespace of its own, so it is the stub
     * that runs and not a class another test declared.
     */
    protected function generatedPolicy(string $name): ResourcePolicy
    {
        $class = "Rhino\\Tests\\GeneratedPolicies\\{$name}";

        if (! class_exists($class, false)) {
            $this->invoke('createPolicies');
            $code = File::get($this->tempDir . "/app/Policies/{$name}.php");
            eval('?>' . str_replace('namespace App\Policies;', 'namespace Rhino\Tests\GeneratedPolicies;', $code));
        }

        return new $class();
    }

    /**
     * A user holding $permissions who belongs to the organizations in $memberOf.
     */
    protected function user(array $permissions, array $memberOf = []): Authenticatable
    {
        return new class($permissions, $memberOf) extends \Illuminate\Foundation\Auth\User {
            public function __construct(public array $granted = [], public array $memberOf = [])
            {
                parent::__construct();
            }

            public function hasPermission(string $permission): bool
            {
                $slug = explode('.', $permission)[0];

                return (bool) array_intersect(['*', "{$slug}.*", $permission], $this->granted);
            }

            public function organizations()
            {
                return new class($this->memberOf) {
                    private mixed $key = null;

                    public function __construct(private array $memberOf)
                    {
                    }

                    public function whereKey($key): self
                    {
                        $this->key = $key;

                        return $this;
                    }

                    public function exists(): bool
                    {
                        return in_array($this->key, $this->memberOf, true);
                    }
                };
            }
        };
    }

    protected function organization(int $id): Organization
    {
        return (new Organization())->forceFill(['id' => $id]);
    }

    // ------------------------------------------------------------------
    // RolePolicy
    // ------------------------------------------------------------------

    public function test_generated_role_policy_reads_follow_permissions(): void
    {
        $policy = $this->generatedPolicy('RolePolicy');
        $role = new Role();

        $this->assertFalse($policy->viewAny(null));
        $this->assertFalse($policy->viewAny($this->user([])));
        $this->assertTrue($policy->viewAny($this->user(['roles.index'])));

        $this->assertFalse($policy->view($this->user(['roles.index']), $role));
        $this->assertTrue($policy->view($this->user(['roles.show']), $role));
    }

    public function test_generated_role_policy_never_allows_a_write(): void
    {
        $policy = $this->generatedPolicy('RolePolicy');
        $role = new Role();

        foreach ([null, $this->user([]), $this->user(['roles.*']), $this->user(['*'])] as $user) {
            $this->assertFalse($policy->create($user));
            $this->assertFalse($policy->update($user, $role));
            $this->assertFalse($policy->delete($user, $role));
            $this->assertFalse($policy->restore($user, $role));
            $this->assertFalse($policy->forceDelete($user, $role));
        }
    }

    // ------------------------------------------------------------------
    // OrganizationPolicy
    // ------------------------------------------------------------------

    public function test_generated_organization_policy_denies_a_member_without_the_permission(): void
    {
        $policy = $this->generatedPolicy('OrganizationPolicy');
        $member = $this->user(['organizations.index', 'organizations.show'], [1]);
        $org = $this->organization(1);

        $this->assertTrue($policy->viewAny($member));
        $this->assertTrue($policy->view($member, $org));

        $this->assertFalse($policy->create($member));
        $this->assertFalse($policy->update($member, $org));
        $this->assertFalse($policy->delete($member, $org));
        $this->assertFalse($policy->viewTrashed($member));
        $this->assertFalse($policy->restore($member, $org));
        $this->assertFalse($policy->forceDelete($member, $org));
    }

    public function test_generated_organization_policy_requires_membership_even_with_every_permission(): void
    {
        $policy = $this->generatedPolicy('OrganizationPolicy');
        $admin = $this->user(['*'], [1]);

        foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertTrue($policy->{$ability}($admin, $this->organization(1)), $ability);
            $this->assertFalse($policy->{$ability}($admin, $this->organization(2)), $ability);
            $this->assertFalse($policy->{$ability}(null, $this->organization(1)), $ability);
        }
    }

    // ------------------------------------------------------------------
    // Routes
    // ------------------------------------------------------------------

    public function test_multi_tenant_routes_are_the_package_routes(): void
    {
        $this->invoke('updateRoutes');

        $this->assertFileEquals(__DIR__ . '/../../routes/api.php', $this->tempDir . '/routes/api.php');
        $this->assertStringContainsString("'computed'", File::get($this->tempDir . '/routes/api.php'));
    }

    public function test_publish_routes_warns_when_another_api_file_is_kept(): void
    {
        File::put($this->tempDir . '/routes/api.php', "<?php\n// my own routes\n");

        \Laravel\Prompts\Prompt::setOutput($this->buffer);
        $this->invoke('publishRoutes');

        $this->assertStringContainsString('my own routes', File::get($this->tempDir . '/routes/api.php'));
        $this->assertStringContainsString('was kept', $this->buffer->fetch());
    }

    // ------------------------------------------------------------------
    // bootstrap/app.php
    // ------------------------------------------------------------------

    public function test_generated_bootstrap_keeps_the_errors_of_a_thrown_validation_exception(): void
    {
        $this->invoke('overwriteBootstrapApp');

        $body = File::get($this->tempDir . '/bootstrap/app.php');
        $this->assertMatchesRegularExpression('/function \(ValidationException.*?\n        \}/s', $body);

        preg_match('/(function \(ValidationException.*?\n        \})/s', $body, $m);
        $handler = eval('use Illuminate\Validation\ValidationException; return ' . $m[1] . ';');
        $response = $handler(ValidationException::withMessages(['title' => 'Observer says no']), request());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(
            ['message' => 'Validation failed', 'errors' => ['title' => ['Observer says no']]],
            $response->getData(true)
        );
    }

    public function test_generated_bootstrap_registers_the_organization_middleware_only_for_multi_tenant(): void
    {
        $path = $this->tempDir . '/bootstrap/app.php';

        $this->invoke('overwriteBootstrapApp', true);
        $this->assertStringContainsString('\Rhino\Http\Middleware\ResolveOrganizationFromRoute::class', File::get($path));

        $this->invoke('overwriteBootstrapApp', false);
        $content = File::get($path);
        $this->assertStringNotContainsString('ResolveOrganizationFromRoute', $content);
        $this->assertStringNotContainsString('{{', $content);
        $this->assertStringContainsString("api: __DIR__.'/../routes/api.php'", $content);
    }

    // ------------------------------------------------------------------
    // Single tenant
    // ------------------------------------------------------------------

    public function test_single_tenant_setup_runs_only_without_organizations(): void
    {
        $this->assertTrue($this->invoke('needsSingleTenantSetup', ['publish']));
        $this->assertTrue($this->invoke('needsSingleTenantSetup', ['publish', 'audit_trail']));
        $this->assertFalse($this->invoke('needsSingleTenantSetup', ['publish', 'multi_tenant']));
        $this->assertFalse($this->invoke('needsSingleTenantSetup', ['audit_trail']));

        // Publishing again in a multi-tenant app must not convert it.
        config(['rhino.route_groups.tenant' => ['prefix' => '{organization}', 'models' => '*']]);
        $this->assertFalse($this->invoke('needsSingleTenantSetup', ['publish']));
    }

    public function test_single_tenant_setup_prepares_the_user_model(): void
    {
        File::put($this->tempDir . '/app/Models/User.php', $this->laravelUserModel());

        $this->invoke('installSingleTenant');
        $this->invoke('installSingleTenant'); // running the wizard again changes nothing

        $content = File::get($this->tempDir . '/app/Models/User.php');
        $this->assertSame(1, substr_count($content, 'use Laravel\Sanctum\HasApiTokens;'));
        $this->assertSame(1, substr_count($content, 'use Rhino\Traits\HasPermissions;'));
        $this->assertStringContainsString('use HasFactory, Notifiable, HasApiTokens, HasPermissions;', $content);
        $this->assertSame(1, substr_count($content, "'permissions' => 'array'"));
        $this->assertStringContainsString("#[Fillable(['name', 'email', 'password'])]", $content);
        $this->assertStringNotContainsString('organizations()', $content);
    }

    public function test_single_tenant_setup_handles_a_casts_property_and_no_factory(): void
    {
        File::put($this->tempDir . '/app/Models/User.php', <<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Foundation\Auth\User as Authenticatable;

            class User extends Authenticatable
            {
                protected $casts = [
                    'password' => 'hashed',
                ];
            }
            PHP);

        $this->invoke('installSingleTenant');

        $content = File::get($this->tempDir . '/app/Models/User.php');
        $this->assertMatchesRegularExpression('/^\s+use HasApiTokens;/m', $content);
        $this->assertMatchesRegularExpression('/^\s+use HasPermissions;/m', $content);
        $this->assertMatchesRegularExpression("/\\\$casts = \[\s+'permissions' => 'array',/", $content);
    }

    public function test_single_tenant_setup_adds_the_permissions_column_once(): void
    {
        File::put($this->tempDir . '/app/Models/User.php', $this->laravelUserModel());

        $this->invoke('installSingleTenant');
        $this->invoke('installSingleTenant');

        $files = glob($this->tempDir . '/database/migrations/*_add_permissions_to_users_table.php');
        $this->assertCount(1, $files);

        \Illuminate\Support\Facades\Schema::create('users', fn ($table) => $table->id());
        $migration = require $files[0];
        $migration->up();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('users', 'permissions'));
        $migration->down();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('users', 'permissions'));
    }

    public function test_sanctum_migration_is_not_published_twice(): void
    {
        $existing = $this->tempDir . '/database/migrations/2020_01_01_000000_create_personal_access_tokens_table.php';
        File::put($existing, '<?php');

        $this->invoke('publishSanctumMigrations');

        $this->assertSame([$existing], glob($this->tempDir . '/database/migrations/*'));
    }

    protected function laravelUserModel(): string
    {
        return <<<'PHP'
            <?php

            namespace App\Models;

            use Illuminate\Database\Eloquent\Attributes\Fillable;
            use Illuminate\Database\Eloquent\Factories\HasFactory;
            use Illuminate\Foundation\Auth\User as Authenticatable;
            use Illuminate\Notifications\Notifiable;

            #[Fillable(['name', 'email', 'password'])]
            class User extends Authenticatable
            {
                use HasFactory, Notifiable;

                protected function casts(): array
                {
                    return [
                        'password' => 'hashed',
                    ];
                }
            }
            PHP;
    }
}
