<?php

namespace Tests\Feature;

use Tests\TestCase;
use Spatie\Permission\Models\Role;
use App\Models\User;
use App\Models\Company;
use App\Models\Partner;
use App\Models\OperationType;
use Laravel\Sanctum\Sanctum;
use Mockery;
use App\Services\OperationService;
use App\Services\CollaboratorBalanceService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

use Illuminate\Foundation\Testing\WithFaker;

class OperationPartnerFieldsTest extends TestCase
{

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $db = __DIR__ . '/../../database/database.sqlite';
        if (file_exists($db)) unlink($db);
        touch($db);
        config()->set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', $db);
        \DB::purge('sqlite');
        \DB::reconnect('sqlite');
        $this->withoutVite();

        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('tin');
            $table->enum('status', ['pending','enabled','disabled','rejected']);
            $table->unsignedBigInteger('creator_id');
            $table->unsignedBigInteger('updator_id')->nullable();
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('phone_number')->index();
            $table->string('email')->index();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password')->nullable();
            $table->string('picture')->nullable();
            $table->enum('status', ['pending','enabled','disabled','rejected']);
            $table->string('feedback', 1000)->nullable();
            $table->rememberToken();
            $table->foreignId('company_id')->nullable();
            $table->unsignedBigInteger('creator_id')->nullable();
            $table->unsignedBigInteger('updator_id')->nullable();
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id');
            $table->string('idcard_number');
            $table->string('idcard_picture');
            $table->string('address');
            $table->decimal('balance', 17, 2)->nullable();
            $table->boolean('has_commissions')->default(true);
            $table->foreignId('company_id');
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->index(['model_id', 'model_type']);
            $table->primary(['role_id', 'model_id', 'model_type']);
        });

        Schema::create('operation_types', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('prefix');
            $table->string('icon_class')->nullable();
            $table->string('amount_field')->nullable();
            $table->unsignedBigInteger('position')->default(1);
            $table->json('fields')->nullable();
            $table->json('fees')->nullable();
            $table->json('commissions')->nullable();
            $table->timestamps();
        });

        OperationType::create([
            'name' => 'Test',
            'code' => 'test',
            'prefix' => 'TST',
            'icon_class' => 'fa',
            'amount_field' => null,
            'position' => 1,
            'fields' => json_encode([]),
            'fees' => null,
            'commissions' => null,
        ]);

        Role::create(['name' => 'partner', 'guard_name' => 'web']);
        Role::create(['name' => 'admin', 'guard_name' => 'web']);
    }

    protected function makeCompany()
    {
        return Company::create([
            'name' => 'Comp',
            'tin' => 'TIN',
            'status' => 'enabled',
            'creator_id' => 1,
        ]);
    }

    protected function makePartnerUser()
    {
        $company = $this->makeCompany();
        $user = User::create([
            'code' => 'P-000001',
            'first_name' => 'Partner',
            'last_name' => 'User',
            'phone_number' => '12345',
            'email' => 'partner@example.com',
            'status' => 'enabled',
            'password' => bcrypt('password'),
            'company_id' => $company->id,
        ]);
        $user->assignRole('partner');
        Partner::create([
            'user_id' => $user->id,
            'idcard_number' => 'ID',
            'idcard_picture' => 'pic',
            'address' => 'addr',
            'company_id' => $company->id,
            'balance' => 0,
        ]);
        return $user;
    }

    protected function makeAdminUser()
    {
        $company = $this->makeCompany();
        $user = User::create([
            'code' => 'A-000001',
            'first_name' => 'Admin',
            'last_name' => 'User',
            'phone_number' => '54321',
            'email' => 'admin@example.com',
            'status' => 'enabled',
            'password' => bcrypt('password'),
            'company_id' => $company->id,
        ]);
        $user->assignRole('admin');
        return $user;
    }

    public function test_partner_cannot_see_hidden_fields_on_create_operation_form()
    {
        $user = $this->makePartnerUser();
        $this->actingAs($user);
        $response = $this->get('/operations/test/create');
        $response->assertOk();
        $response->assertDontSee('Type de client');
        $response->assertDontSee('Partenaire (optionnel)');
        $response->assertDontSee('Frais de course (manuel)');
        $response->assertDontSee('Commission de la plateforme (manuel)');
    }

    public function test_partner_can_create_operation_without_hidden_fields()
    {
        $user = $this->makePartnerUser();
        Sanctum::actingAs($user);

        $serviceMock = Mockery::mock(OperationService::class);
        $serviceMock->shouldReceive('getOperationValidator')->andReturn([[], []]);
        $serviceMock->shouldReceive('createOperation')->andReturn([null, (object)['code' => 'X', 'amount' => 0, 'fee' => 0, 'data' => (object)['platform_commission' => 0]]]);
        $serviceMock->shouldReceive('renderText')->andReturn('ok');
        app()->instance(OperationService::class, $serviceMock);

        $balanceMock = Mockery::mock(CollaboratorBalanceService::class);
        $balanceMock->shouldReceive('getBalance')->andReturn(-1);
        $balanceMock->shouldReceive('debitOrFail')->andReturnNull();
        app()->instance(CollaboratorBalanceService::class, $balanceMock);

        $response = $this->postJson('/api/v1/operations/test/store', []);
        $response->assertStatus(200);
        $response->assertJson(['message' => 'ok']);
    }

    public function test_non_partner_sees_all_fields_and_validation_behaves_as_before()
    {
        $user = $this->makeAdminUser();
        $this->actingAs($user);
        $response = $this->get('/operations/test/create');
        $response->assertOk();
        $response->assertSee('Type de client');
        $response->assertSee('Partenaire (optionnel)');
        $response->assertSee('Frais de course (manuel)');
        $response->assertSee('Commission de la plateforme (manuel)');

        Sanctum::actingAs($user);
        $serviceMock = Mockery::mock(OperationService::class);
        $serviceMock->shouldReceive('getOperationValidator')->andReturn([[], []]);
        app()->instance(OperationService::class, $serviceMock);

        $response = $this->postJson('/api/v1/operations/test/store', []);
        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['client_type', 'manual_fee', 'manual_platform_commission']);
    }
}
