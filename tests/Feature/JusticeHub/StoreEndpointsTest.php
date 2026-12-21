<?php

namespace Tests\Feature\JusticeHub;

use App\Models\CaseRecord;
use App\Models\Complaint;
use App\Models\Hub;
use App\Models\Lookup;
use App\Models\Partner;
use App\Models\Staff;
use App\Support\PathwayOptions;
use Database\Seeders\IndicatorSeeder;
use Database\Seeders\LookupSeeder;
use Database\Seeders\TrainingSeeder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Verifies that every store/mutation endpoint:
 *   - Returns a redirect (302) on success
 *   - Persists the correct record to the database
 */
class StoreEndpointsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LookupSeeder::class);
        \DB::table('locations')->insert(['province' => 'Sindh', 'district' => 'Hyderabad', 'taluka' => 'Hyderabad']);
        $this->seed(TrainingSeeder::class);
        $this->seed(IndicatorSeeder::class);
        $this->asHead();
    }

    // ─── Intake ──────────────────────────────────────────────────

    public function test_lookup_partner_import_preserves_settings_and_deleted_options_stay_deleted(): void
    {
        $group = 'intake.pathway_specific';
        $parent = PathwayOptions::NGO;
        Partner::create(['id' => 'P-QA-1', 'category' => 'NGO', 'name' => 'Test desk']);
        Partner::create(['id' => 'P-QA-2', 'category' => 'NGO', 'name' => 'Retired desk']);
        $disabled = Lookup::create([
            'group_key' => $group, 'parent_value' => $parent, 'value' => 'Retired desk',
            'is_active' => false, 'label' => 'Custom label', 'sort_order' => 12,
        ]);
        $migration = require database_path('migrations/2026_12_21_000001_import_intake_pathway_options.php');
        $migration->up();
        $migration->up();
        $this->assertFalse($disabled->refresh()->is_active);
        $this->assertSame('Custom label', $disabled->label);
        $this->assertSame(12, $disabled->sort_order);
        $this->assertCount(2, Lookup::getOptions('intake.consent'));
        $this->get(route('lookups.options.json', ['group_key' => $group, 'panel' => 1]))
            ->assertOk()->assertSee('Test desk')->assertSee('Custom label')->assertSee('lookup-parent-filter');

        $option = Lookup::where('group_key', $group)->where('value', 'Test desk')->sole();
        $this->patch(route('lookups.option.update', $option), [
            'label' => 'Renamed desk', 'parent_value' => $parent, 'sort_order' => 2,
        ])->assertSessionHasNoErrors();
        $this->get(route('intake.create'))->assertOk()->assertViewHas('pathwayOptions', fn ($lists) => in_array('Renamed desk', array_column($lists[$parent], 'label'), true))->assertDontSee('Retired desk');
        $this->post(route('lookups.option.toggle', $option))->assertSessionHasNoErrors();
        $this->get(route('intake.create'))->assertOk()->assertViewHas('pathwayOptions', fn ($lists) => !in_array('Renamed desk', array_column($lists[$parent], 'label'), true));
        $this->post(route('lookups.option.toggle', $option))->assertSessionHasNoErrors();
        $this->get(route('intake.create'))->assertViewHas('pathwayOptions', fn ($lists) => in_array('Renamed desk', array_column($lists[$parent], 'label'), true));
        $this->delete(route('lookups.option.destroy', $option))->assertSessionHasNoErrors();
        $this->assertNotContains('Test desk', array_column(PathwayOptions::byPathway()[$parent], 'value'));
        $this->assertDatabaseHas('partners', ['id' => 'P-QA-1', 'name' => 'Test desk']);
    }

    public function test_lookup_removing_other_from_adr_does_not_change_government_choices(): void
    {
        $adr = 'ADR / Dispute Resolution Support';
        $other = Lookup::where('group_key', 'intake.pathway_specific')
            ->where('parent_value', $adr)->where('value', 'Other')->sole();
        $this->delete(route('lookups.option.destroy', $other))->assertSessionHasNoErrors();
        $options = PathwayOptions::byPathway();
        $this->assertNotContains('Other', array_column($options[$adr], 'value'));
        $this->assertContains('Other', array_column($options[PathwayOptions::GOVERNMENT], 'value'));
        $data = $this->validIntakeData(Hub::first()->id);
        $data['assignedPathway'] = $adr;
        $data['pathwaySpecific'] = 'Other';
        $this->post(route('intake.store'), $data)->assertSessionHasErrors('pathwaySpecific');
    }

    public function test_intake_creates_case_record(): void
    {
        Mail::fake();
        Notification::fake();
        $hub = Hub::first();

        $this->post(route('intake.store'), $this->validIntakeData($hub->id))
            ->assertRedirect();

        $this->assertDatabaseHas('cases', ['name' => 'Fatima Bibi', 'hub_id' => $hub->id]);
    }

    public function test_specific_pathways_follow_settings_and_save_the_value_without_reassigning(): void
    {
        Mail::fake();
        Notification::fake();
        $primary = 'Legal Advice / Consultation';
        $group = 'intake.pathway_specific';
        $this->get(route('intake.create'))->assertOk();
        $legacy = Lookup::create([
            'group_key' => $group,
            'value' => 'Justice Hub Coordinator',
            'label' => 'Legal Advice',
            'parent_value' => 'Legal Advise / Consultation',
            'sort_order' => 11,
        ]);
        $this->getJson(route('lookups.options.json', ['group_key' => $group]))
            ->assertOk()->assertJsonFragment(['selected_parent' => $primary]);
        $this->post(route('lookups.option.store'), [
            'group_key' => $group,
            'label' => 'Justicehub Coordinator',
            'value' => 'Justicehub Coordinator',
            'parent_value' => $primary,
        ])->assertSessionHasNoErrors();

        $page = $this->get(route('intake.create'))->assertOk()->assertSee('Justicehub Coordinator');
        $options = $page->viewData('pathwayOptions');
        $this->assertSame(['SLACC', 'Justice Hub Lawyer', 'NAZ Assist', 'Other', 'Legal Advice', 'Justicehub Coordinator'],
            array_column($options[$primary], 'label'));
        $this->assertNotContains('Justice Hub Coordinator', array_column($options['Mediation'], 'value'));

        $input = array_merge($this->validIntakeData(Hub::firstOrFail()->id), [
            'assignedPathway' => $primary,
            'pathwaySpecific' => 'Justice Hub Coordinator',
            'assignedCoordinator' => 'Another staff member',
        ]);
        $this->post(route('intake.store'), $input)->assertSessionHasNoErrors()->assertRedirect(route('cases.index'));
        $this->assertDatabaseHas('cases', [
            'pathway_specific' => 'Justice Hub Coordinator',
            'assigned_to' => $input['staffReceiving'],
        ]);
        $this->post(route('intake.store'), array_merge($input, ['assignedPathway' => 'Mediation']))
            ->assertSessionHasErrors('pathwaySpecific');

        $this->post(route('lookups.option.toggle', $legacy))->assertRedirect();
        $this->assertNotContains('Justice Hub Coordinator', array_column(
            $this->get(route('intake.create'))->viewData('pathwayOptions')[$primary], 'value'
        ));
        $this->post(route('intake.store'), $input)->assertSessionHasErrors('pathwaySpecific');
        $this->assertDatabaseCount('cases', 1);
    }

    public function test_custom_pathways_support_reused_values_parent_changes_and_partners(): void
    {
        $group = 'intake.pathway_specific';
        $this->post(route('lookups.option.store'), [
            'group_key' => 'intake.assigned_pathway',
            'label' => 'New primary',
            'value' => 'new-primary',
        ])->assertSessionHasNoErrors();
        $option = [
            'group_key' => $group,
            'parent_value' => 'new-primary',
            'label' => 'A & B "Services"',
            'value' => 'SLACC',
        ];
        $this->post(route('lookups.option.store'), $option)->assertSessionHasNoErrors();
        $this->post(route('lookups.option.store'), $option)->assertSessionHasErrors('value');
        $this->post(route('lookups.option.store'), array_merge($option, ['parent_value' => 'Missing']))
            ->assertSessionHasErrors('parent_value');
        $row = Lookup::where('group_key', $group)->where('parent_value', 'new-primary')->firstOrFail();
        $options = $this->get(route('intake.create'))->assertOk()->viewData('pathwayOptions');
        $this->assertSame([['value' => 'SLACC', 'label' => $option['label']]], $options['new-primary']);

        $this->patch(route('lookups.option.update', $row), [
            'label' => 'Updated referral',
            'parent_value' => 'Mediation',
            'sort_order' => 0,
        ])->assertSessionHasNoErrors();
        Partner::create(['id' => 'P-123', 'name' => 'ADR partner', 'category' => 'ADR']);
        Partner::create(['id' => 'P-124', 'name' => 'Govt partner', 'category' => 'Government']);
        $options = $this->get(route('intake.create'))->assertOk()->viewData('pathwayOptions');
        $this->assertSame([], $options['new-primary']);
        $this->assertSame('Updated referral', $options['Mediation'][0]['label']);
        $this->assertNotContains('ADR partner', array_column($options['ADR / Dispute Resolution Support'], 'value'));
        $this->assertNotContains('Govt partner', array_column($options['Government Department / Public Institution'], 'value'));
        $this->delete(route('lookups.option.destroy', $row))->assertRedirect();
        $options = $this->get(route('intake.create'))->assertOk()->viewData('pathwayOptions');
        $this->assertNotContains('SLACC', array_column($options['Mediation'], 'value'));

        $this->post(route('lookups.option.store'), [
            'group_key' => $group,
            'label' => 'General assistance',
            'value' => 'general',
        ])->assertSessionHasNoErrors();
        $options = $this->get(route('intake.create'))->assertOk()->viewData('pathwayOptions');
        foreach ($options as $specifics) {
            $this->assertContains('general', array_column($specifics, 'value'));
        }
    }

    // ─── Outreach ────────────────────────────────────────────────

    public function test_outreach_creates_activity(): void
    {
        $hub = Hub::first();

        $this->post(route('outreach.store'), [
            'date'               => now()->toDateString(),
            'hub_id'             => $hub->id,
            'type'               => 'awareness',
            'location'           => 'District Community Hall',
            'facilitator'        => 'Rashida Khan',
            'total_participants' => 45,
        ])->assertRedirect();

        $this->assertDatabaseHas('outreach_activities', ['facilitator' => 'Rashida Khan']);
    }

    // ─── Complaint ───────────────────────────────────────────────

    public function test_complaint_creates_record(): void
    {
        $hub = Hub::first();

        $this->withSession(['active_hub' => $hub->id])
            ->post(route('complaints.store'), [
                'description'  => 'Staff was dismissive during intake process.',
                'category'     => 'conduct',
                'severity'     => 'high',
                'submitted_by' => 'Anonymous Client',
            ])->assertRedirect();

        $this->assertDatabaseHas('complaints', [
            'submitted_by' => 'Anonymous Client',
            'severity'     => 'high',
        ]);
    }

    public function test_complaint_action_creates_record(): void
    {
        $hub       = Hub::first();
        $complaint = Complaint::create([
            'complaint_uid'  => 'CMP-STORE01',
            'submitted_date' => now()->toDateString(),
            'submitted_by'   => 'Test Client',
            'category'       => 'process',
            'severity'       => 'medium',
            'sla_days'       => 14,
            'description'    => 'Complaint for store test',
            'hub_id'         => $hub->id,
            'status'         => 'open',
        ]);

        $this->post(route('complaints.action', $complaint), [
            'note'       => 'Reviewed case files and scheduled follow-up.',
            'new_status' => 'in-progress',
        ])->assertRedirect();

        $this->assertDatabaseHas('complaint_actions', [
            'complaint_id' => $complaint->id,
            'note'         => 'Reviewed case files and scheduled follow-up.',
        ]);
        $this->assertDatabaseHas('complaints', [
            'id'     => $complaint->id,
            'status' => 'in-progress',
        ]);
    }

    // ─── Evidence ────────────────────────────────────────────────

    public function test_evidence_creates_record(): void
    {
        $this->post(route('evidence.store'), [
            'type'    => 'recognition',
            'title'   => 'UNDP Best Practice Award 2025',
            'summary' => 'Recognized as best practice in access to justice.',
            'date'    => now()->subDays(10)->toDateString(),
            'issuer'  => 'UNDP Pakistan',
        ])->assertRedirect();

        $this->assertDatabaseHas('evidence', ['title' => 'UNDP Best Practice Award 2025']);
    }

    public function test_evidence_verify_marks_as_verified(): void
    {
        $evidence = \App\Models\Evidence::create([
            'evidence_uid' => 'EV-STORE01',
            'type'         => 'recognition',
            'title'        => 'Evidence to verify',
            'summary'      => 'Summary',
            'date'         => now()->toDateString(),
            'issuer'       => 'UNDP',
            'verified'     => false,
        ]);

        $this->post(route('evidence.verify', $evidence))->assertRedirect();

        $this->assertDatabaseHas('evidence', ['id' => $evidence->id, 'verified' => 1]);
    }

    // ─── Feedback ────────────────────────────────────────────────

    public function test_feedback_creates_record(): void
    {
        $hub = Hub::first();

        $this->withSession(['active_hub' => $hub->id])
            ->post(route('feedback.store'), [
                'score_overall'     => 4,
                'score_helpfulness' => 5,
                'score_respect'     => 5,
                'channel'           => 'in-person',
            ])->assertRedirect();

        $this->assertDatabaseHas('feedback', [
            'score_overall' => 4,
            'channel'       => 'in-person',
        ]);
    }

    // ─── Staff Training ──────────────────────────────────────────

    public function test_staff_training_log_creates_record(): void
    {
        $staff = Staff::factory()->create(['hub_id' => Hub::first()->id, 'status' => 'active']);

        $this->post(route('staff.training', $staff), [
            'training_code' => 'SOP-CORE',
            'completed_on'  => now()->subDays(5)->toDateString(),
            'delivered_by'  => 'UNDP Facilitator',
        ])->assertRedirect();

        $this->assertDatabaseHas('staff_trainings', [
            'staff_id'    => $staff->id,
            'delivered_by' => 'UNDP Facilitator',
        ]);
    }

    // ─── Learning ────────────────────────────────────────────────

    public function test_reflection_creates_record(): void
    {
        $this->post(route('learning.reflection'), [
            'title'        => 'Monthly Team Reflection — April',
            'date'         => now()->toDateString(),
            'description'  => 'We discussed key challenges in case intake.',
            'key_learning' => 'Early risk screening reduces SLA breaches.',
        ])->assertRedirect();

        $this->assertDatabaseHas('reflections', ['title' => 'Monthly Team Reflection — April']);
    }

    public function test_case_study_creates_record(): void
    {
        $this->post(route('learning.case-study'), [
            'title'            => 'GBV Survivor — ADR Success',
            'narrative'        => 'Detailed narrative of how mediation resolved the dispute.',
            'impact_statement' => 'Client regained custody and financial support.',
        ])->assertRedirect();

        $this->assertDatabaseHas('case_studies', ['title' => 'GBV Survivor — ADR Success']);
    }

    // ─── Lookup Admin ────────────────────────────────────────────

    public function test_lookup_group_store_creates_group(): void
    {
        $this->post(route('lookups.group.store'), [
            'group_key'   => 'custom.test-category',
            'first_value' => 'option-a',
            'first_label' => 'Option A',
        ])->assertRedirect();

        $this->assertDatabaseHas('lookups', [
            'group_key' => 'custom.test-category',
            'value'     => 'option-a',
        ]);
    }

    public function test_lookup_option_store_adds_to_group(): void
    {
        $this->post(route('lookups.option.store'), [
            'group_key' => 'case.urgency',
            'value'     => 'Standard',
            'label'     => 'Standard',
        ])->assertRedirect();

        $this->assertSame(168, \App\Enums\UrgencyLevel::Standard->slaHours());
        $this->assertSame('muted', \App\Enums\UrgencyLevel::Standard->badge());
        $this->assertSame('var(--ink-3)', \App\Enums\UrgencyLevel::Standard->color());
        $this->assertDatabaseHas('lookups', [
            'group_key' => 'case.urgency',
            'value'     => 'Standard',
            'label'     => 'Standard',
        ]);
    }

    public function test_lookup_option_toggle_flips_active_state(): void
    {
        $lookup = \App\Models\Lookup::where('group_key', 'case.urgency')->first();
        $originalState = $lookup->is_active;

        $this->post(route('lookups.option.toggle', $lookup))->assertRedirect();

        $this->assertDatabaseHas('lookups', [
            'id'        => $lookup->id,
            'is_active' => !$originalState,
        ]);
    }

    // ─── Case Mutations ──────────────────────────────────────────

    public function test_case_approve_sets_decision_and_status(): void
    {
        $hub  = Hub::first();
        $case = CaseRecord::create([
            'case_uid'      => 'CL-STORE01',
            'case_ref'      => 'CA-STORE01',
            'hub_id'        => $hub->id,
            'name'          => 'Store Test Client',
            'gender'        => 'Male',
            'age'           => 35,
            'intake_date'   => now()->toDateString(),
            'status'        => 'Pending Approval',
            'disposition'   => 'adr',
            'urgency'       => 'Medium',
            'risk'          => 'Low',
            'primary_issue' => 'Family Law',
            'consent'       => true,
            'sla_met'       => true,
        ]);

        $this->post(route('cases.approve', $case))->assertRedirect();

        $this->assertDatabaseHas('cases', [
            'id'                => $case->id,
            'approval_decision' => 'approved',
            'status'            => 'Active',
        ]);
    }

    public function test_case_reject_stores_reason(): void
    {
        $hub  = Hub::first();
        $case = CaseRecord::create([
            'case_uid'      => 'CL-STORE02',
            'case_ref'      => 'CA-STORE02',
            'hub_id'        => $hub->id,
            'name'          => 'Rejection Test Client',
            'gender'        => 'Female',
            'age'           => 25,
            'intake_date'   => now()->toDateString(),
            'status'        => 'Pending Approval',
            'disposition'   => 'litigation',
            'urgency'       => 'High',
            'risk'          => 'Medium',
            'primary_issue' => 'Labour',
            'consent'       => true,
            'sla_met'       => false,
        ]);

        $this->post(route('cases.reject', $case), [
            'rejection_reason' => 'Insufficient documentation provided.',
        ])->assertRedirect();

        $this->assertDatabaseHas('cases', [
            'id'                => $case->id,
            'approval_decision' => 'rejected',
            'rejection_reason'  => 'Insufficient documentation provided.',
        ]);
    }

    // ─── Helpers ─────────────────────────────────────────────────

    private function validIntakeData(string $hubId): array
    {
        return [
            'hubLocation'       => $hubId,
            'staffReceiving'    => auth()->user()->name,
            'consent'           => 'Yes, I consent',
            'heardAboutUs'      => 'Community Outreach / Awareness Session',
            'fullName'          => 'Fatima Bibi',
            'fatherHusbandName' => 'Abdul Rehman',
            'gender'            => 'Female',
            'age'               => 32,
            'maritalStatus'     => 'Married',
            'religion'          => 'Muslim',
            'educationLevel'    => 'Primary',
            'monthlyIncome'     => 'Less than 30,000',
            'disabilityStatus'  => 'No',
            'primaryContact'    => '03001234567',
            'tehsil'            => 'Hyderabad',
            'district'          => 'Hyderabad',
            'preferredLanguage' => 'Sindhi',
            'category'          => 'Family Law',
            'urgencyLevel'      => 'Medium',
            'issueDescription'  => 'Help with family law.',
            'assignedPathway'   => 'Legal Advice / Consultation',
            'pathwaySpecific'   => 'SLACC',
        ];
    }
}
