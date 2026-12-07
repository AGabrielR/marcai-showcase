<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Tenant;
use App\Services\ProspectService;
use App\Support\DemoTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TenantTestCase;

class ClassCapacityTest extends TenantTestCase
{
    use RefreshDatabase;

    protected function book(Tenant $tenant, Service $service, string $date, string $time, string $phone, array $extra = [])
    {
        return $this->from($this->tenantUrl($tenant))->post($this->tenantUrl($tenant, '/agendar'), [
            'service_id' => $service->id,
            'scheduled_date' => $date,
            'start_time' => $time,
            'customer_name' => 'Aluno '.substr($phone, -4),
            'customer_phone' => $phone,
        ] + $extra);
    }

    protected function slots(Tenant $tenant, Service $service, string $date, string $query = '')
    {
        return collect($this->getJson($this->tenantUrl($tenant, "/disponibilidade?service={$service->id}&date={$date}{$query}"))->json('slots'))->keyBy('time');
    }

    public function test_a_class_takes_bookings_until_it_is_full(): void
    {
        $tenant = $this->makeTenant();
        $class = $this->makeService($tenant, 2, ['capacity' => 3]);
        $date = $this->nextWeekday();

        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0001')->assertSessionHasNoErrors();
        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0002')->assertSessionHasNoErrors();

        $slot = $this->slots($tenant, $class, $date)['10:00'];
        $this->assertTrue($slot['available']);
        $this->assertSame(1, $slot['remaining']);
        $this->assertSame(3, $slot['capacity']);

        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0003')->assertSessionHasNoErrors();

        $slot = $this->slots($tenant, $class, $date)['10:00'];
        $this->assertFalse($slot['available']);
        $this->assertSame('Turma lotada', $slot['reason']);

        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0004')->assertSessionHasErrors('start_time');
        $this->assertSame(3, Appointment::withoutGlobalScope('tenant')->count());
    }

    public function test_the_same_phone_cannot_take_two_seats_in_one_class(): void
    {
        $tenant = $this->makeTenant();
        $class = $this->makeService($tenant, 1, ['capacity' => 10]);
        $date = $this->nextWeekday();

        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0001')->assertSessionHasNoErrors();
        $this->book($tenant, $class, $date, '10:00', '11999990001')->assertSessionHasErrors('start_time');

        $this->assertSame(1, Appointment::withoutGlobalScope('tenant')->count());
    }

    public function test_a_class_blocks_other_services_and_other_class_times_that_overlap(): void
    {
        $tenant = $this->makeTenant();
        $class = $this->makeService($tenant, 2, ['capacity' => 8]);
        $individual = $this->makeService($tenant);
        $date = $this->nextWeekday();

        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0001')->assertSessionHasNoErrors();

        $individualSlots = $this->slots($tenant, $individual, $date);
        $this->assertFalse($individualSlots['10:00']['available']);
        $this->assertFalse($individualSlots['10:30']['available']);
        $this->assertTrue($individualSlots['11:00']['available']);

        $classSlots = $this->slots($tenant, $class, $date);
        $this->assertTrue($classSlots['10:00']['available']);
        $this->assertFalse($classSlots['10:30']['available']);
        $this->assertFalse($classSlots['09:30']['available']);
    }

    public function test_an_individual_booking_keeps_the_class_from_starting_there(): void
    {
        $tenant = $this->makeTenant();
        $class = $this->makeService($tenant, 1, ['capacity' => 8]);
        $individual = $this->makeService($tenant);
        $date = $this->nextWeekday();

        $this->book($tenant, $individual, $date, '10:00', '(11) 99999-0001')->assertSessionHasNoErrors();

        $slot = $this->slots($tenant, $class, $date)['10:00'];
        $this->assertFalse($slot['available']);
        $this->assertSame('Horário já reservado', $slot['reason']);
    }

    public function test_each_coach_has_their_own_class(): void
    {
        $tenant = $this->makeTenant(['professionals_enabled' => true]);
        $class = $this->makeService($tenant, 1, ['capacity' => 2]);
        $ana = Professional::factory()->create(['tenant_id' => $tenant->id]);
        $bia = Professional::factory()->create(['tenant_id' => $tenant->id]);
        $date = $this->nextWeekday();

        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0001', ['professional_id' => $ana->id])->assertSessionHasNoErrors();
        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0002', ['professional_id' => $ana->id])->assertSessionHasNoErrors();

        $this->assertFalse($this->slots($tenant, $class, $date, "&professional={$ana->id}")['10:00']['available']);
        $this->assertSame(2, $this->slots($tenant, $class, $date, "&professional={$bia->id}")['10:00']['remaining']);
    }

    public function test_cancelling_gives_the_seat_back(): void
    {
        $tenant = $this->makeTenant();
        $class = $this->makeService($tenant, 1, ['capacity' => 2]);
        $date = $this->nextWeekday();

        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0001');
        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0002');
        $first = Appointment::withoutGlobalScope('tenant')->orderBy('id')->first();

        $this->actingAs($this->makeOwner($tenant))
            ->patch($this->tenantUrl($tenant, '/painel/agendamentos/'.$first->id), ['status' => 4])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $this->slots($tenant, $class, $date)['10:00']['remaining']);
    }

    public function test_rescheduling_a_student_into_another_class_respects_the_seats(): void
    {
        $tenant = $this->makeTenant();
        $class = $this->makeService($tenant, 1, ['capacity' => 2]);
        $date = $this->nextWeekday();

        $this->book($tenant, $class, $date, '10:00', '(11) 99999-0001');
        $this->book($tenant, $class, $date, '11:00', '(11) 99999-0002');
        $this->book($tenant, $class, $date, '11:00', '(11) 99999-0003');
        $moving = Appointment::withoutGlobalScope('tenant')->orderBy('id')->first();
        $owner = $this->makeOwner($tenant);

        $this->actingAs($owner)
            ->patch($this->tenantUrl($tenant, '/painel/agendamentos/'.$moving->id.'/reagendar'), ['scheduled_date' => $date, 'start_time' => '11:00'])
            ->assertSessionHasErrors('start_time');

        $this->actingAs($owner)
            ->patch($this->tenantUrl($tenant, '/painel/agendamentos/'.$moving->id.'/reagendar'), ['scheduled_date' => $date, 'start_time' => '12:00'])
            ->assertSessionHasNoErrors();

        $this->assertSame('12:00:00', $moving->refresh()->start_time);
    }

    public function test_the_agenda_groups_the_class_with_its_seat_count(): void
    {
        $tenant = $this->makeTenant();
        $class = $this->makeService($tenant, 1, ['capacity' => 12, 'name' => 'WOD']);
        $date = $this->nextWeekday();

        foreach (['0001', '0002', '0003'] as $end) {
            $this->book($tenant, $class, $date, '10:00', "(11) 99999-{$end}");
        }

        $this->actingAs($this->makeOwner($tenant))
            ->get($this->tenantUrl($tenant, '/painel/dashboard?date='.$date))
            ->assertInertia(function (AssertableInertia $page) {
                $row = collect($page->toArray()['props']['agenda']['rows'])->firstWhere('time', '10:00');
                $this->assertSame([['service' => 'WOD', 'professional' => null, 'location' => null, 'enrolled' => 3, 'capacity' => 12, 'remaining' => 9]], $row['classes']);
                $this->assertTrue($row['appointments'][0]['in_class']);
            });
    }

    public function test_capacity_is_ignored_for_quotes_home_visits_and_one_seat(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->makeOwner($tenant);
        $base = ['slots' => 1, 'color' => '#0D9488', 'active' => true];

        foreach ([['name' => 'Aula', 'capacity' => 12], ['name' => 'Tattoo', 'capacity' => 12, 'quote_form' => 2], ['name' => 'Avulsa', 'capacity' => 1]] as $fields) {
            $this->actingAs($owner)->post($this->tenantUrl($tenant, '/painel/servicos'), $fields + $base)->assertSessionHasNoErrors();
        }

        $services = Service::withoutGlobalScope('tenant')->get()->keyBy('name');
        $this->assertSame(12, $services['Aula']->capacity);
        $this->assertTrue($services['Aula']->isClass());
        $this->assertNull($services['Tattoo']->capacity);
        $this->assertNull($services['Avulsa']->capacity);
    }

    public function test_the_crossfit_template_creates_classes_and_the_category_finds_it(): void
    {
        $template = DemoTemplates::get('crossfit');
        $this->assertSame(15, $template['items'][0][6]);
        $this->assertSame('crossfit', app(ProspectService::class)->nicheFromCategory('CrossFit Box · Academia'));
        $this->assertSame('academia', app(ProspectService::class)->nicheFromCategory('Academia de ginástica'));
        $this->assertSame('personal', app(ProspectService::class)->nicheFromCategory('Personal trainer'));
        $this->assertSame(20, DemoTemplates::get('academia')['items'][0][6]);
    }
}
