<?php

namespace Tests\Feature\JusticeHub;

use App\Enums\UserRole;
use App\Exports\CasesExport;
use App\Models\CaseRecord;
use App\Models\Complaint;
use App\Models\Evidence;
use App\Models\Feedback;
use App\Models\Hub;
use App\Models\User;
use Database\Seeders\LookupSeeder;
use Tests\TestCase;

/**
 * Verifies that filter/search parameters on index routes
 * correctly scope the results shown in the response.
 *
 * Strategy: create two records with distinct, identifiable
 * values; apply a filter that matches only one; assert
 * the matching record's UID is visible and the other is not.
 */
class FilterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LookupSeeder::class);
        $this->asHead();
    }

    // ─── Cases ───────────────────────────────────────────────────

    public function test_cases_filter_by_disposition_litigation(): void
    {
        $hub   = Hub::first();
        $caseA = $this->makeCase($hub->id, ['case_uid' => 'CL-FILT01', 'disposition' => 'litigation']);
        $caseB = $this->makeCase($hub->id, ['case_uid' => 'CL-FILT02', 'disposition' => 'adr']);

        $this->get(route('cases.index', ['disposition' => 'litigation']))
            ->assertOk()
            ->assertSee('CL-FILT01')
            ->assertDontSee('CL-FILT02');
    }

    public function test_cases_filter_by_disposition_adr(): void
    {
        $hub   = Hub::first();
        $caseA = $this->makeCase($hub->id, ['case_uid' => 'CL-FILT03', 'disposition' => 'advice-only']);
        $caseB = $this->makeCase($hub->id, ['case_uid' => 'CL-FILT04', 'disposition' => 'adr']);

        $this->get(route('cases.index', ['disposition' => 'adr']))
            ->assertOk()
            ->assertSee('CL-FILT04')
            ->assertDontSee('CL-FILT03');
    }

    public function test_cases_pathway_tiles_lists_and_report_use_the_same_cases(): void
    {
        $hub = Hub::firstOrFail();
        $government = 'Government Department / Public Institution';
        $rows = [
            'DIRECT' => ['ADR / Dispute Resolution Support', 'Federal Ombudsman'],
            'GOV-OMB' => [$government, 'Provincial Ombudsman / Mohtasib'],
            'GOV' => [$government, 'Police'],
            'GOV-NULL' => [$government, null],
            'OTHER' => ['Other', null],
            'NGO' => ['Civil Society / NGO / CSO / NPO', 'Ombudsman'],
            'REF' => ['Referral', null],
            'MED' => ['Mediation', null],
            'COURT' => ['Court Representation', null],
            'ADVICE' => ['Legal Advice / Consultation', null],
        ];
        foreach ($rows as $uid => [$pathway, $specific]) {
            $this->makeCase($hub->id, [
                'case_uid' => $uid, 'case_ref' => 'REF-'.$uid, 'disposition' => null,
                'assigned_pathway' => $pathway, 'pathway_specific' => $specific,
            ]);
        }
        $this->makeCase(Hub::whereKeyNot($hub->id)->firstOrFail()->id, [
            'assigned_pathway' => $government, 'pathway_specific' => 'Federal Ombudsman',
        ]);

        $referred = ['GOV', 'GOV-NULL', 'OTHER', 'NGO', 'REF'];
        $expected = [
            'adr' => ['DIRECT', 'GOV-OMB'], 'referred' => $referred,
            'mediation' => ['MED'], 'legal_advice' => ['ADVICE'], 'court' => ['COURT'],
        ];
        foreach ($expected as $key => $uids) {
            $this->assertCaseResults(['hub' => $hub->id, 'pathway' => $key], $uids);
        }
        $this->assertCaseResults(['hub' => $hub->id, 'disposition' => 'adr'], ['DIRECT', 'GOV-OMB', 'MED']);
        $this->assertCaseResults(['hub' => $hub->id, 'disposition' => 'referred'], $referred);
    }

    public function test_cases_saved_disposition_takes_precedence_over_pathway(): void
    {
        $hub = Hub::firstOrFail();
        $this->makeCase($hub->id, [
            'case_uid' => 'EXPLICIT-REF', 'assigned_pathway' => 'Government Department / Public Institution',
            'pathway_specific' => 'Federal Ombudsman', 'disposition' => 'referred',
        ]);
        $this->makeCase($hub->id, [
            'case_uid' => 'EXPLICIT-ADR', 'assigned_pathway' => 'Other', 'disposition' => 'adr',
        ]);

        $this->assertCaseResults(['disposition' => 'adr'], ['EXPLICIT-ADR']);
        $this->assertCaseResults(['disposition' => 'referred'], ['EXPLICIT-REF']);
        $this->assertCaseResults(['pathway' => 'adr'], ['EXPLICIT-REF']);
        $this->assertCaseResults(['pathway' => 'referred'], ['EXPLICIT-ADR']);
    }

    public function test_cases_pathway_counts_and_results_respect_the_users_hub(): void
    {
        $hub = Hub::firstOrFail();
        $other = Hub::whereKeyNot($hub->id)->firstOrFail();
        foreach ([$hub, $other] as $location) {
            $this->makeCase($location->id, [
                'case_uid' => 'OMB-'.$location->id, 'assigned_pathway' => 'Government Department / Public Institution',
                'pathway_specific' => 'Federal Ombudsman', 'disposition' => null,
            ]);
            $this->makeCase($location->id, [
                'case_uid' => 'OTHER-'.$location->id, 'assigned_pathway' => 'Other', 'disposition' => null,
            ]);
        }
        foreach ([UserRole::HubCoordinator, UserRole::DataEntry] as $role) {
            $user = User::factory()->create(['role' => $role, 'hub_id' => $hub->id]);
            $user->assignRole($role->value);
            $this->actingAs($user);
            $this->assertCaseResults(['pathway' => 'adr'], ['OMB-'.$hub->id]);
            $this->assertCaseResults(['pathway' => 'referred'], ['OTHER-'.$hub->id]);
        }
    }

    private function assertCaseResults(array $filters, array $expected): void
    {
        $page = $this->get(route('cases.index', $filters))->assertOk();
        $type = isset($filters['pathway']) ? 'pathway' : 'disposition';
        $this->assertSame(count($expected), $page->viewData($type.'Counts')[$filters[$type]]);
        $this->assertSame(count($expected), $page->viewData('counts')['total']);
        $this->assertSame(count($expected), $page->viewData('cases')->total());
        $this->assertEqualsCanonicalizing($expected, $page->viewData('cases')->pluck('case_uid')->all());
        $this->assertEqualsCanonicalizing($expected, (new CasesExport($filters))->query()->pluck('case_uid')->all());
    }

    public function test_cases_filter_by_status_active(): void
    {
        $hub   = Hub::first();
        $caseA = $this->makeCase($hub->id, ['case_uid' => 'CL-FILT05', 'status' => 'Active']);
        $caseB = $this->makeCase($hub->id, ['case_uid' => 'CL-FILT06', 'status' => 'Closed']);

        $this->get(route('cases.index', ['status' => 'active']))
            ->assertOk()
            ->assertSee('CL-FILT05')
            ->assertDontSee('CL-FILT06');
    }

    public function test_cases_search_by_name(): void
    {
        $hub = Hub::first();
        $this->makeCase($hub->id, ['case_uid' => 'CL-FILT07', 'name' => 'Zubaida Sultana Alpha']);
        $this->makeCase($hub->id, ['case_uid' => 'CL-FILT08', 'name' => 'Rahim Beta Client']);

        $this->get(route('cases.index', ['search' => 'Zubaida Sultana Alpha']))
            ->assertOk()
            ->assertSee('CL-FILT07')
            ->assertDontSee('CL-FILT08');
    }

    public function test_cases_search_by_case_uid(): void
    {
        $hub = Hub::first();
        $this->makeCase($hub->id, ['case_uid' => 'CL-SRCH01']);
        $this->makeCase($hub->id, ['case_uid' => 'CL-SRCH02']);

        $this->get(route('cases.index', ['search' => 'CL-SRCH01']))
            ->assertOk()
            ->assertSee('CL-SRCH01')
            ->assertDontSee('CL-SRCH02');
    }

    public function test_cases_no_filter_returns_all(): void
    {
        $hub = Hub::first();
        $this->makeCase($hub->id, ['case_uid' => 'CL-ALL01']);
        $this->makeCase($hub->id, ['case_uid' => 'CL-ALL02']);

        $this->get(route('cases.index'))
            ->assertOk()
            ->assertSee('CL-ALL01')
            ->assertSee('CL-ALL02');
    }

    public function test_cases_filter_by_verified_las_connection(): void
    {
        $hub = Hub::first();
        $this->makeCase($hub->id, [
            'case_uid' => 'CL-LAS-CONNECTED',
            'assigned_pathway' => 'Representation in Court',
            'external_case_id' => 3327,
            'meta' => [
                'las_link_status' => 'verified',
                'las_match_method' => 'cnic_name',
            ],
        ]);
        $this->makeCase($hub->id, [
            'case_uid' => 'CL-LAS-NOT-CONNECTED',
            'assigned_pathway' => 'Representation in Court',
            'external_case_id' => 3963,
            'meta' => ['las_link_status' => 'ambiguous'],
        ]);

        $this->get(route('cases.index', ['cms_link' => 'connected']))
            ->assertOk()
            ->assertSee('CL-LAS-CONNECTED')
            ->assertDontSee('CL-LAS-NOT-CONNECTED');
    }

    public function test_cases_filter_by_missing_or_unverified_las_connection(): void
    {
        $hub = Hub::first();
        $this->makeCase($hub->id, [
            'case_uid' => 'CL-LAS-VERIFIED',
            'assigned_pathway' => 'Representation in Court',
            'external_case_id' => 3327,
            'meta' => [
                'las_link_status' => 'verified',
                'las_match_method' => 'cnic_name',
            ],
        ]);
        $this->makeCase($hub->id, [
            'case_uid' => 'CL-LAS-AMBIGUOUS',
            'assigned_pathway' => 'Representation in Court',
            'external_case_id' => 3963,
            'meta' => ['las_link_status' => 'ambiguous'],
        ]);
        $this->makeCase($hub->id, [
            'case_uid' => 'CL-LAS-MISSING',
            'assigned_pathway' => 'Representation in Court',
            'external_case_id' => null,
            'meta' => ['las_link_status' => 'not_found'],
        ]);

        $this->get(route('cases.index', ['cms_link' => 'not_connected']))
            ->assertOk()
            ->assertDontSee('CL-LAS-VERIFIED')
            ->assertSee('CL-LAS-AMBIGUOUS')
            ->assertSee('CL-LAS-MISSING');
    }

    // ─── Evidence ────────────────────────────────────────────────

    public function test_evidence_filter_by_type_recognition(): void
    {
        Evidence::create([
            'evidence_uid' => 'EV-FILT01',
            'type'         => 'recognition',
            'title'        => 'Award Alpha Recognition',
            'summary'      => 'Summary A',
            'date'         => now()->toDateString(),
            'issuer'       => 'UNDP',
            'verified'     => false,
        ]);
        Evidence::create([
            'evidence_uid' => 'EV-FILT02',
            'type'         => 'replication',
            'title'        => 'Replication Beta Initiative',
            'summary'      => 'Summary B',
            'date'         => now()->toDateString(),
            'issuer'       => 'UNICEF',
            'verified'     => false,
        ]);

        $this->get(route('evidence.index', ['type' => 'recognition']))
            ->assertOk()
            ->assertSee('Award Alpha Recognition')
            ->assertDontSee('Replication Beta Initiative');
    }

    public function test_evidence_filter_by_verified_shows_only_verified(): void
    {
        Evidence::create([
            'evidence_uid' => 'EV-FILT03',
            'type'         => 'recognition',
            'title'        => 'Verified Evidence Title',
            'summary'      => 'Summary',
            'date'         => now()->toDateString(),
            'issuer'       => 'UNDP',
            'verified'     => true,
        ]);
        Evidence::create([
            'evidence_uid' => 'EV-FILT04',
            'type'         => 'recognition',
            'title'        => 'Unverified Evidence Title',
            'summary'      => 'Summary',
            'date'         => now()->toDateString(),
            'issuer'       => 'UNDP',
            'verified'     => false,
        ]);

        $this->get(route('evidence.index', ['verified' => '1']))
            ->assertOk()
            ->assertSee('Verified Evidence Title')
            ->assertDontSee('Unverified Evidence Title');
    }

    public function test_evidence_no_filter_returns_all_types(): void
    {
        Evidence::create([
            'evidence_uid' => 'EV-FILT05',
            'type'         => 'policy-citation',
            'title'        => 'Policy Citation Alpha',
            'summary'      => 'Summary',
            'date'         => now()->toDateString(),
            'issuer'       => 'UNDP',
            'verified'     => false,
        ]);
        Evidence::create([
            'evidence_uid' => 'EV-FILT06',
            'type'         => 'integration',
            'title'        => 'Integration Beta',
            'summary'      => 'Summary',
            'date'         => now()->toDateString(),
            'issuer'       => 'UNICEF',
            'verified'     => false,
        ]);

        $this->get(route('evidence.index'))
            ->assertOk()
            ->assertSee('Policy Citation Alpha')
            ->assertSee('Integration Beta');
    }

    // ─── Feedback ────────────────────────────────────────────────

    public function test_feedback_filter_by_channel_phone(): void
    {
        $hub = Hub::first();

        Feedback::create([
            'feedback_uid'      => 'FB-FILT01',
            'channel'           => 'phone',
            'score_overall'     => 4,
            'score_helpfulness' => 4,
            'score_respect'     => 4,
            'hub_id'            => $hub->id,
            'date'              => now()->toDateString(),
        ]);
        Feedback::create([
            'feedback_uid'      => 'FB-FILT02',
            'channel'           => 'sms',
            'score_overall'     => 3,
            'score_helpfulness' => 3,
            'score_respect'     => 3,
            'hub_id'            => $hub->id,
            'date'              => now()->toDateString(),
        ]);

        $this->get(route('feedback.index', ['channel' => 'phone']))
            ->assertOk()
            ->assertSee('FB-FILT01')
            ->assertDontSee('FB-FILT02');
    }

    public function test_feedback_filter_by_channel_digital(): void
    {
        $hub = Hub::first();

        Feedback::create([
            'feedback_uid'      => 'FB-FILT03',
            'channel'           => 'digital',
            'score_overall'     => 5,
            'score_helpfulness' => 5,
            'score_respect'     => 5,
            'hub_id'            => $hub->id,
            'date'              => now()->toDateString(),
        ]);
        Feedback::create([
            'feedback_uid'      => 'FB-FILT04',
            'channel'           => 'in-person',
            'score_overall'     => 4,
            'score_helpfulness' => 4,
            'score_respect'     => 4,
            'hub_id'            => $hub->id,
            'date'              => now()->toDateString(),
        ]);

        $this->get(route('feedback.index', ['channel' => 'digital']))
            ->assertOk()
            ->assertSee('FB-FILT03')
            ->assertDontSee('FB-FILT04');
    }

    // ─── Helpers ─────────────────────────────────────────────────

    private function makeCase(string $hubId, array $overrides = []): CaseRecord
    {
        return CaseRecord::create(array_merge([
            'case_uid'      => 'CL-' . rand(10000, 99999),
            'case_ref'      => 'CA-' . rand(10000, 99999),
            'hub_id'        => $hubId,
            'name'          => 'Filter Test Client',
            'gender'        => 'Female',
            'age'           => 28,
            'intake_date'   => now()->toDateString(),
            'status'        => 'Active',
            'disposition'   => 'adr',
            'urgency'       => 'Medium',
            'risk'          => 'Low',
            'primary_issue' => 'Family Law',
            'consent'       => true,
            'sla_met'       => true,
        ], $overrides));
    }
}
