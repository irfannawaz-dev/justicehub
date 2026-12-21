<?php

namespace Tests\Feature\JusticeHub;

use App\Models\CaseRecord;
use App\Models\Complaint;
use App\Models\Hub;
use App\Models\Lookup;
use App\Models\Partner;
use App\Models\Staff;
use App\Models\User;
use App\Support\PathwayOptions;
use Database\Seeders\LookupSeeder;
use Database\Seeders\TrainingSeeder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Verifies validation rules on every store endpoint:
 *   - invalid / missing data → session errors (web redirect back)
 *   - whitelist violations → session errors
 *   - date constraints (before_or_equal:today, after:X) → session errors
 */
class FormValidationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(LookupSeeder::class);
        \DB::table('locations')->insert(['province' => 'Sindh', 'district' => 'Hyderabad', 'taluka' => 'Hyderabad']);
        $this->seed(TrainingSeeder::class);
        $this->asHead();
    }

    // ─── Intake ──────────────────────────────────────────────────

    public function test_intake_requires_name_gender_age_contact(): void
    {
        $this->post(route('intake.store'), [])
            ->assertSessionHasErrors(['fullName', 'gender', 'age', 'primaryContact']);
    }

    public function test_intake_rejects_age_above_max(): void
    {
        $data = array_merge($this->validIntakeData(), ['age' => 150]);
        $this->post(route('intake.store'), $data)
            ->assertSessionHasErrors('age');
    }

    public function test_intake_rejects_invalid_cnic_and_phone_numbers_even_with_unavailable_checked(): void
    {
        Mail::fake();
        Notification::fake();
        $invalid = ['cnic' => '123456789012X', 'primaryContact' => '0300123456x', 'alternativeContact' => 'abcdefghijk'];
        foreach ([
            $invalid,
            $invalid + ['cnicUnknownChk' => '1', 'contactUnknownChk' => 'on'],
            ['cnic' => '12345', 'primaryContact' => '0300123456', 'alternativeContact' => '123'],
            ['cnic' => '12345678901234', 'primaryContact' => '030012345678', 'alternativeContact' => '123456789012'],
        ] as $input) {
            $this->post(route('intake.store'), $input + $this->validIntakeData())
                ->assertSessionHasErrors(['cnic', 'primaryContact', 'alternativeContact']);
        }
        $this->post(route('intake.store'), ['contactUnknownChk' => '0', 'primaryContact' => 'text'] + $this->validIntakeData())
            ->assertSessionHasErrors('primaryContact');
        $this->assertDatabaseCount('cases', 0);
    }

    public function test_intake_preserves_leading_zeroes_and_saves_unavailable_numbers_as_null(): void
    {
        Mail::fake();
        Notification::fake();
        $data = $this->validIntakeData();
        $this->post(route('intake.store'), [
            'cnic' => '0123456789012', 'alternativeContact' => '03101234567', 'pathwaySpecificOther' => 'stale draft',
        ] + $data)
            ->assertSessionHasNoErrors()->assertRedirect(route('cases.index'));
        $case = CaseRecord::firstOrFail();
        $this->assertNull($case->pathway_specific_other);
        $this->assertSame('0123456789012', $case->cnic);
        $this->assertSame('03001234567', $case->primary_contact);
        $this->assertSame('03101234567', $case->alternative_contact);

        unset($data['primaryContact']);
        $this->post(route('intake.store'), [
            'cnicUnknownChk' => '1', 'cnicUnavailableReason' => '999',
            'contactUnknownChk' => '1', 'contactUnavailableReason' => '998',
        ] + $data)
            ->assertSessionHasNoErrors()->assertRedirect(route('cases.index'));
        $this->assertDatabaseHas('cases', ['cnic' => null, 'cnic_hash' => null, 'primary_contact' => null]);
        $case = CaseRecord::whereNull('primary_contact')->sole();
        $this->assertSame('999', $case->meta['cnic_unavailable_reason']);
        $this->assertSame('998', $case->meta['contact_unavailable_reason']);
        $this->get(route('cases.show', $case))->assertOk()->assertSee("Don't know")->assertSee('Refused to answer');
        $export = new \App\Exports\CasesExport();
        $row = array_combine($export->headings(), $export->map($case));
        $this->assertSame("Don't know", $row['CNIC Unavailable Reason']);
        $this->assertSame('Refused to answer', $row['Primary Contact Unavailable Reason']);

        $this->patch(route('cases.update-intake', $case), ['name' => $case->name, 'cnic' => '0123456789012'])
            ->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('cnic_unavailable_reason', $case->refresh()->meta);
        $this->assertArrayNotHasKey('cnic_unavailable_reason_label', $case->meta);
        $this->assertSame('998', $case->meta['contact_unavailable_reason']);
        $this->patch(route('cases.update-intake', $case), ['name' => $case->name, 'primary_contact' => '03001234567'])
            ->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('contact_unavailable_reason', $case->refresh()->meta);
        $this->assertArrayNotHasKey('contact_unavailable_reason_label', $case->meta);
    }

    public function test_intake_requires_an_active_reason_for_each_unavailable_number(): void
    {
        $group = 'intake.unavailable_reason';
        $this->assertSame([
            999 => "Don't know", 998 => 'Refused to answer',
            997 => 'Not applicable', 888 => 'Data not available',
        ], Lookup::selectOptions($group));
        $this->get(route('intake.create'))->assertOk()
            ->assertSee('name="cnicUnavailableReason"', false)
            ->assertSee('name="contactUnavailableReason"', false)
            ->assertSee('-- Select reason --');
        $data = ['cnicUnknownChk' => 'on', 'contactUnknownChk' => '1'] + $this->validIntakeData();
        unset($data['primaryContact']);
        foreach ([[], ['cnicUnavailableReason' => '0999', 'contactUnavailableReason' => 'unknown']] as $input) {
            $this->post(route('intake.store'), $input + $data)
                ->assertSessionHasErrors(['cnicUnavailableReason', 'contactUnavailableReason']);
        }
        $reason = Lookup::where('group_key', $group)->where('value', '997')->sole();
        $this->post(route('lookups.option.toggle', $reason))->assertSessionHasNoErrors();
        $this->post(route('intake.store'), ['cnicUnavailableReason' => '997', 'contactUnavailableReason' => '888'] + $data)
            ->assertSessionHasErrors('cnicUnavailableReason')->assertSessionDoesntHaveErrors('contactUnavailableReason');
        $this->assertDatabaseCount('cases', 0);
    }

    public function test_intake_reasons_are_independent_and_use_the_settings_label_at_registration(): void
    {
        Mail::fake();
        Notification::fake();
        $group = 'intake.unavailable_reason';
        $reason = Lookup::where('group_key', $group)->where('value', '888')->sole();
        $this->patch(route('lookups.option.update', $reason), ['label' => 'No data recorded', 'sort_order' => 4])
            ->assertSessionHasNoErrors();
        $this->get(route('intake.create'))->assertOk()->assertSee('No data recorded');
        $data = $this->validIntakeData();
        $this->post(route('intake.store'), [
            'cnicUnknownChk' => '1', 'cnicUnavailableReason' => '888', 'contactUnavailableReason' => '998',
        ] + $data)->assertSessionHasNoErrors();
        $case = CaseRecord::sole();
        $this->assertSame('03001234567', $case->primary_contact);
        $this->assertArrayNotHasKey('contact_unavailable_reason', $case->meta);
        $this->delete(route('lookups.option.destroy', $reason))->assertSessionHasNoErrors();
        $this->assertSame('No data recorded', $case->refresh()->meta['cnic_unavailable_reason_label']);
        unset($data['primaryContact']);
        $this->post(route('intake.store'), [
            'contactUnknownChk' => '1', 'contactUnavailableReason' => '997', 'cnic' => '0123456789012',
            'cnicUnavailableReason' => '888',
        ] + $data)->assertSessionHasNoErrors();
        $second = CaseRecord::whereNull('primary_contact')->sole();
        $this->assertSame('0123456789012', $second->cnic);
        $this->assertArrayNotHasKey('cnic_unavailable_reason', $second->meta);
        $this->assertSame('Not applicable', $second->meta['contact_unavailable_reason_label']);
    }

    public function test_intake_edit_validates_changed_numbers_and_preserves_legacy_formatting(): void
    {
        Mail::fake();
        Notification::fake();
        $this->post(route('intake.store'), ['cnic' => '0123456789012'] + $this->validIntakeData())
            ->assertSessionHasNoErrors();
        $case = CaseRecord::firstOrFail();
        $url = route('cases.update-intake', $case);
        $this->patch($url, [
            'name' => 'Test', 'cnic' => 'not a number', 'primary_contact' => 'abc', 'alternative_contact' => 'xyz',
        ])->assertSessionHasErrors(['cnic', 'primary_contact', 'alternative_contact']);
        $case->update(['primary_contact' => '0300-1234567']);
        $this->patch($url, [
            'name' => 'Edited', 'cnic' => $case->cnic, 'primary_contact' => '0300-1234567',
        ])->assertSessionHasNoErrors();
        $this->assertSame('0300-1234567', $case->refresh()->primary_contact);
        $this->assertNotNull($case->cnic_hash);
        $this->patch($url, ['name' => 'Edited', 'cnic' => ''])->assertSessionHasNoErrors();
        $this->assertNull($case->refresh()->cnic_hash);
    }

    public function test_intake_lookup_rejects_non_numeric_client_identifiers(): void
    {
        $this->getJson(route('api.client-lookup', ['cnic' => 'abcdefghijklm', 'phone' => 'abcdefghijk']))
            ->assertUnprocessable()->assertJsonValidationErrors(['cnic', 'phone']);
    }

    private function removeAdrOther(): void
    {
        $other = Lookup::where('group_key', 'intake.pathway_specific')
            ->where('parent_value', CaseRecord::ADR_PATHWAY)->where('value', 'Other')->sole();
        $this->delete(route('lookups.option.destroy', $other))->assertSessionHasNoErrors();
    }

    public function test_intake_adr_other_only_appears_when_enabled_in_settings(): void
    {
        $adr = 'ADR / Dispute Resolution Support';
        $this->removeAdrOther();
        Partner::create(['id' => 'P-test-1', 'name' => 'Other', 'category' => 'ADR']);
        Partner::create(['id' => 'P-test-2', 'name' => 'ADR partner', 'category' => 'ADR']);
        $choices = fn () => array_column($this->get(route('intake.create'))->assertOk()->viewData('pathwayOptions')[$adr], 'value');
        $this->assertNotContains('Other', $choices());
        $this->post(route('lookups.option.store'), [
            'group_key' => 'intake.pathway_specific', 'parent_value' => $adr,
            'value' => 'Other', 'label' => 'Other',
        ])->assertSessionHasNoErrors();
        $row = Lookup::where('group_key', 'intake.pathway_specific')->where('parent_value', $adr)
            ->where('value', 'Other')->firstOrFail();
        $this->assertContains('Other', $choices());
        $this->post(route('lookups.option.toggle', $row))->assertRedirect();
        $this->assertNotContains('Other', $choices());
        $this->post(route('lookups.option.toggle', $row))->assertRedirect();
        $this->assertContains('Other', $choices());
        $this->delete(route('lookups.option.destroy', $row))->assertRedirect();
        $this->seed(LookupSeeder::class);
        $this->assertNotContains('Other', $choices());
        $this->assertNotContains('ADR partner', $choices());
        $transfer = PathwayOptions::byPathway();
        $this->assertNotContains('Other', array_column($transfer[$adr], 'value'));
        $this->assertContains('Other', array_column($transfer['Mediation'], 'value'));
        $this->post(route('intake.store'), [
            'assignedPathway' => $adr, 'pathwaySpecific' => 'Other',
        ] + $this->validIntakeData())->assertSessionHasErrors('pathwaySpecific');
        $this->assertDatabaseCount('cases', 0);
    }

    public function test_intake_and_transfers_reject_removed_pathway_choices(): void
    {
        Mail::fake();
        Notification::fake();
        $data = $this->validIntakeData();
        $this->post(route('intake.store'), $data)->assertSessionHasNoErrors();
        $case = CaseRecord::firstOrFail();
        $adr = 'ADR / Dispute Resolution Support';
        $this->removeAdrOther();
        $transfer = [
            'transfer_type' => 'pathway', 'to_pathway' => $adr, 'to_pathway_specific' => 'Other',
            'reason' => 'Needs dispute resolution', 'transfer_date' => today()->toDateString(),
            'to_assignee' => 'Test Coordinator',
        ];
        $this->post(route('cases.reassign', $case), $transfer)->assertSessionHasErrors('to_pathway_specific');
        $this->assertFalse($case->transfers()->exists());
        $transfer['to_pathway_specific'] = 'Provincial Ombudsman';
        $this->post(route('cases.reassign', $case), $transfer)->assertSessionHasNoErrors();
        $this->assertTrue($case->transfers()->where('to_pathway_specific', 'Provincial Ombudsman')->exists());

        $row = Lookup::where('group_key', 'intake.assigned_pathway')->where('value', $adr)->firstOrFail();
        $this->post(route('lookups.option.toggle', $row))->assertRedirect();
        $pending = $case->transfers()->sole();
        $this->post(route('cases.transfer.approve', [$case, $pending]))->assertSessionHas('error');
        $this->assertSame('pending', $pending->refresh()->status);
        $this->assertSame($data['assignedPathway'], $case->refresh()->assigned_pathway);
        $this->post(route('intake.store'), ['assignedPathway' => $adr, 'pathwaySpecific' => null] + $data)
            ->assertSessionHasErrors('assignedPathway');
        $this->assertDatabaseCount('cases', 1);
    }

    public function test_intake_accepts_only_lawyers_shown_in_the_assignment_dropdown(): void
    {
        Mail::fake();
        Notification::fake();
        $data = ['pathwaySpecific' => 'Justice Hub Lawyer'] + $this->validIntakeData();
        $lawyer = User::factory()->create([
            'role' => 'lawyer', 'hub_id' => $data['hubLocation'], 'is_active' => true, 'is_ghost' => false,
        ]);
        $this->get(route('intake.create'))->assertOk()
            ->assertViewHas('lawyers', fn ($lawyers) => $lawyers->contains('id', $lawyer->id));
        $input = ['assignedLawyer' => (string) $lawyer->id] + $data;
        $this->post(route('intake.store'), $input)->assertSessionHasNoErrors();
        $case = CaseRecord::sole();
        $this->assertSame($lawyer->id, $case->meta['intake_lawyer_id']);
        $this->assertSame($lawyer->name, $case->assigned_to);
        $lawyer->update(['is_active' => false]);
        $this->post(route('intake.store'), $input)->assertSessionHasErrors('assignedLawyer');
        $lawyer->update(['is_active' => true, 'is_ghost' => true]);
        $this->post(route('intake.store'), $input)->assertSessionHasErrors('assignedLawyer');
        $this->post(route('intake.store'), ['assignedLawyer' => auth()->id()] + $data)->assertSessionHasErrors('assignedLawyer');
        $this->assertDatabaseCount('cases', 1);
    }

    public function test_intake_requires_assigned_pathway(): void
    {
        $data = $this->validIntakeData();
        unset($data['assignedPathway']);
        $this->post(route('intake.store'), $data)
            ->assertSessionHasErrors('assignedPathway');
    }

    public function test_intake_data_entry_sees_active_options_for_their_hub_without_lookup_management(): void
    {
        $user = $this->asDataEntry();
        $this->get(route('intake.create'))->assertOk()
            ->assertViewHas('hubs', fn ($hubs) => $hubs->keys()->all() === [$user->hub_id])
            ->assertViewHas('pathwayOptions', PathwayOptions::byPathway());
        $this->getJson(route('lookups.options.json', ['group_key' => 'intake.pathway_specific']))->assertForbidden();
    }

    public function test_intake_government_settings_control_save_edit_disable_and_delete(): void
    {
        Mail::fake();
        Notification::fake();
        $group = 'intake.pathway_specific';
        $gov = PathwayOptions::GOVERNMENT;
        $values = fn () => array_column(PathwayOptions::byPathway()[$gov], 'value');
        Partner::create(['id' => 'QA-GOV', 'category' => 'Government', 'name' => 'Regional office']);
        (require database_path('migrations/2026_12_21_000001_import_intake_pathway_options.php'))->up();
        $this->assertEqualsCanonicalizing(['Other', 'Regional office'], $values());
        $this->assertCount(2, Lookup::getOptions($group, $gov));
        $this->post(route('lookups.option.store'), [
            'group_key' => $group, 'parent_value' => $gov, 'label' => 'District desk', 'value' => 'district-desk',
        ])->assertSessionHasNoErrors();
        $desk = Lookup::where('group_key', $group)->where('value', 'district-desk')->firstOrFail();
        $this->patch(route('lookups.option.update', $desk), [
            'label' => 'Public desk', 'parent_value' => $gov, 'sort_order' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['value' => 'district-desk', 'label' => 'Public desk'], PathwayOptions::byPathway()[$gov][0]);
        $input = ['assignedPathway' => $gov, 'pathwaySpecific' => 'district-desk',
            'heardAboutUs' => 'Government Department', 'govtReferralDept' => 'Deputy Commissioner Office',
            'complaintDepartment' => 'stale department', 'pathwayNgoName' => 'stale organisation',
        ] + $this->validIntakeData();
        $this->post(route('intake.store'), $input)->assertSessionHasNoErrors();
        $case = CaseRecord::firstOrFail();
        $this->assertSame('district-desk', $case->pathway_specific);
        $this->assertSame('district-desk', $case->pathway_govt_dept);
        $this->assertSame('Deputy Commissioner Office', $case->meta['govt_referral_dept']);
        $this->assertNull($case->complaint_department);
        $this->assertNull($case->pathway_ngo_name);
        $this->post(route('lookups.option.toggle', $desk))->assertRedirect();
        $this->assertNotContains('district-desk', $values());
        $this->post(route('intake.store'), $input)->assertSessionHasErrors('pathwaySpecific');
        $this->delete(route('lookups.option.destroy', $desk))->assertRedirect();
        $this->assertSame('district-desk', $case->refresh()->pathway_specific);
        $this->assertCount(2, Lookup::getOptions($group, $gov));
        $this->assertDatabaseCount('cases', 1);
    }

    public function test_intake_consent_and_ngo_choices_use_saved_values_after_a_label_change(): void
    {
        Mail::fake();
        Notification::fake();
        $declined = Lookup::where('group_key', 'intake.consent')->where('value', Lookup::CONSENT_NO)->firstOrFail();
        $this->assertCount(2, Lookup::getOptions('intake.consent'));
        $this->patch(route('lookups.option.update', $declined), [
            'label' => 'Consent declined', 'sort_order' => 0,
        ])->assertSessionHasNoErrors();
        $this->get(route('intake.create'))->assertOk()->assertSee('Consent declined');
        $this->post(route('lookups.option.toggle', $declined))->assertSessionHasErrors('value');
        $this->delete(route('lookups.option.destroy', $declined))->assertSessionHasErrors('value');
        $this->post(route('lookups.option.store'), [
            'group_key' => 'intake.pathway_specific', 'parent_value' => PathwayOptions::NGO,
            'value' => 'ngo-team', 'label' => 'Local support team',
        ])->assertSessionHasNoErrors();
        $data = [
            'consent' => Lookup::CONSENT_NO, 'assignedPathway' => PathwayOptions::NGO,
            'pathwaySpecific' => 'ngo-team', 'heardAboutUs' => 'NGO / CSO / NPO',
            'ngoReferralOrg' => 'Aurat Foundation', 'govtReferralDept' => 'stale',
        ] + $this->validIntakeData();
        $this->post(route('intake.store'), $data)->assertSessionHasErrors('noConsentReason');
        $this->post(route('intake.store'), ['noConsentReason' => 'Limited contact'] + $data)->assertSessionHasNoErrors();
        $case = CaseRecord::sole();
        $this->assertFalse($case->consent);
        $this->assertSame('Aurat Foundation', $case->meta['ngo_referral_org']);
        $this->assertSame('Limited contact', $case->no_consent_reason);
        $this->assertSame('ngo-team', $case->pathway_specific);
        $this->assertSame('ngo-team', $case->pathway_ngo_name);
        $this->assertArrayNotHasKey('govt_referral_dept', $case->meta);
        $this->assertSame('NGO / CSO / NPO', $case->referral_source);
        $this->assertSame($data['category'], $case->primary_issue);
        $this->assertSame($data['district'], $case->district);
        $this->assertSame($data['tehsil'], $case->tehsil);
        $this->assertSame($data['preferredLanguage'], $case->language);
        $this->assertSame($data['gender'], $case->gender);
        $this->assertSame($data['maritalStatus'], $case->marital_status);
        $this->assertSame($data['monthlyIncome'], $case->income_bracket);
        $this->assertSame($data['disabilityStatus'], $case->disability_status);
        $this->assertSame($data['educationLevel'], $case->education_level);
        $this->assertSame($data['religion'], $case->religion);
        $this->assertSame($data['urgencyLevel'], $case->urgency->value);
        $this->assertSame($data['staffReceiving'], $case->staff_receiving);
        $this->assertSame($data['hubLocation'], $case->hub_id);
        $this->assertSame($data['assignedPathway'], $case->assigned_pathway);
    }

    public function test_intake_rejects_stale_choices_and_keeps_empty_groups_editable(): void
    {
        $group = 'intake.education_level';
        $this->assertNotEmpty(Lookup::getOptions($group));
        foreach (Lookup::where('group_key', $group)->get() as $option) {
            $this->delete(route('lookups.option.destroy', $option))->assertSessionHasNoErrors();
        }
        $this->assertSame([], Lookup::getOptions($group));
        $this->get(route('settings.index', ['lookup_group' => $group]))->assertOk()
            ->assertViewHas('activeLookupGroup', $group);
        $data = [
            'staffReceiving' => 'Missing staff', 'tehsil' => 'Wrong taluka', 'unionCouncil' => 'Unknown council',
            'consent' => 'Maybe', 'heardAboutUs' => 'Government Department', 'govtReferralDept' => 'Unknown office',
        ] + $this->validIntakeData();
        $this->post(route('intake.store'), $data)->assertSessionHasErrors([
            'staffReceiving', 'tehsil', 'unionCouncil', 'educationLevel', 'consent', 'govtReferralDept',
        ]);
        $this->assertDatabaseCount('cases', 0);
        $this->post(route('lookups.option.store'), [
            'group_key' => $group, 'value' => 'program-1', 'label' => 'New programme',
        ])->assertSessionHasNoErrors();
        $this->assertSame(['program-1' => 'New programme'], Lookup::selectOptions($group));
    }

    public function test_intake_import_keeps_existing_settings_partners_and_cases(): void
    {
        $group = 'intake.pathway_specific';
        $gov = PathwayOptions::GOVERNMENT;
        $adr = CaseRecord::ADR_PATHWAY;
        $govRows = Lookup::where('group_key', $group)->where('parent_value', $gov);
        $nadra = Lookup::create(['group_key' => $group, 'parent_value' => $gov, 'value' => 'NADRA']);
        $nadra->update(['label' => 'Retired desk', 'is_active' => false, 'sort_order' => 6]);
        $shared = Lookup::create(['group_key' => $group, 'value' => 'BISP', 'label' => 'Shared']);
        Partner::create(['id' => 'P-100', 'category' => 'Government', 'name' => 'NADRA']);
        Partner::create(['id' => 'P-101', 'category' => 'Government', 'name' => 'District desk']);
        Partner::create(['id' => 'P-102', 'category' => 'ADR', 'name' => 'ADR desk']);
        Partner::create(['id' => 'P-103', 'category' => 'NGO', 'name' => 'NGO desk']);
        Partner::create(['id' => 'P-104', 'category' => 'ADR', 'name' => 'Other']);
        Partner::create(['id' => 'P-105', 'category' => 'Government', 'name' => ' District desk ']);
        $before = Partner::orderBy('id')->get()->toArray();
        $this->assertNotContains('District desk', array_column(Lookup::getOptions($group, $gov), 'value'));
        $migration = require database_path('migrations/2026_12_21_000001_import_intake_pathway_options.php');
        $migration->up();
        $migration->up();
        $this->assertContains('District desk', array_column(Lookup::getOptions($group, $gov), 'value'));
        $this->assertSame($before, Partner::orderBy('id')->get()->toArray());
        $this->assertFalse($nadra->refresh()->is_active);
        $this->assertSame('Retired desk', $nadra->label);
        $this->assertSame(6, $nadra->sort_order);
        $this->assertSame(1, (clone $govRows)->where('value', 'District desk')->count());
        $this->assertFalse((clone $govRows)->where('value', 'BISP')->exists());
        $this->assertNull($shared->refresh()->parent_value);
        $options = PathwayOptions::byPathway();
        $this->assertNotContains('NADRA', array_column($options[$gov], 'value'));
        $this->assertContains('NGO desk', array_column($options[PathwayOptions::NGO], 'value'));
        $this->assertSame(1, array_count_values(array_column($options[$adr], 'value'))['Other']);
        $this->assertContains('ADR desk', array_column($options[$adr], 'value'));
        $desk = Lookup::where('group_key', $group)->where('value', 'District desk')->firstOrFail();
        $this->delete(route('lookups.option.destroy', $desk))->assertRedirect();
        $this->assertNotContains('District desk', array_column(PathwayOptions::byPathway()[$gov], 'value'));
    }

    public function test_lookup_panel_matches_intake_for_both_ombudsman_names_and_preserves_parent_on_edit(): void
    {
        $group = 'intake.complaint_department';
        $office = 'Provincial Ombudsman';
        $alias = $office.' / Mohtasib';
        Partner::create(['id' => 'QA-PROV', 'category' => 'Government', 'name' => $alias]);
        (require database_path('migrations/2026_12_21_000001_import_intake_pathway_options.php'))->up();
        $this->post(route('lookups.option.store'), [
            'group_key' => $group, 'parent_value' => $office, 'value' => 'desk', 'label' => 'Test desk',
        ])->assertSessionHasNoErrors();
        $desk = Lookup::where('group_key', $group)->where('value', 'desk')->sole();
        $this->patch(route('lookups.option.update', $desk), [
            'label' => 'Desk <A> & B', 'sort_order' => 9900,
        ])->assertSessionHasNoErrors();
        $this->assertSame($office, $desk->refresh()->parent_value);
        $this->assertSame(PathwayOptions::departmentsFor($office), PathwayOptions::departmentsFor($alias));
        $this->assertSame('desk', array_key_last(PathwayOptions::departmentsFor($alias)));
        $this->assertArrayNotHasKey('desk', PathwayOptions::departmentsFor('Federal Ombudsman'));
        $this->post(route('lookups.option.store'), [
            'group_key' => $group, 'parent_value' => $alias, 'value' => 'desk', 'label' => 'Duplicate',
        ])->assertSessionHasErrors('value');

        $query = ['group_key' => $group];
        $json = $this->getJson(route('lookups.options.json', $query))->assertOk()->json();
        foreach ([$office, 'Federal Ombudsman'] as $name) {
            $parent = collect($json['parents'])->sole(fn ($p) => PathwayOptions::parentKey($p['value']) === strtolower($name));
            $rows = collect($json['options'])->where('selected_parent', $parent['value'])->where('is_active', true);
            $this->assertSame(array_keys(PathwayOptions::departmentsFor($name)), $rows->pluck('value')->all());
        }
        $panel = route('lookups.options.json', $query + ['panel' => 1]);
        $this->get($panel)->assertOk()->assertSee('lookup-parent-filter')->assertSee('Desk <A> & B')
            ->assertDontSee('Desk <A> & B', false);
        $this->asHubAdmin(Hub::firstOrFail()->id);
        $this->get($panel)->assertForbidden();
    }

    public function test_intake_rejects_inactive_lookups_and_wrong_ombudsman_departments(): void
    {
        Mail::fake();
        Notification::fake();
        $primary = 'Provincial Ombudsman';
        $input = ['assignedPathway' => CaseRecord::ADR_PATHWAY, 'pathwaySpecific' => $primary] + $this->validIntakeData();
        $this->post(route('lookups.option.store'), [
            'group_key' => 'intake.complaint_department', 'parent_value' => 'Federal Ombudsman',
            'label' => 'National Office', 'value' => 'national',
        ])->assertSessionHasNoErrors();
        $this->assertSame(PathwayOptions::departmentsFor('Federal Ombudsman'), PathwayOptions::departmentsFor('Federal Ombudsman / Mohtasib'));
        $this->assertArrayHasKey('national', PathwayOptions::departmentsFor('Federal Ombudsman / Mohtasib'));
        $this->assertSame([], PathwayOptions::departmentsFor('Ombudsman for Protection against Harassment of Women at Workplace'));
        $this->post(route('intake.store'), ['complaintDepartment' => 'national'] + $input)
            ->assertSessionHasErrors('complaintDepartment');
        $this->post(route('intake.store'), ['complaintDepartment' => 'BISP'] + $input)
            ->assertSessionHasNoErrors();
        $this->assertSame('BISP', CaseRecord::firstOrFail()->complaint_department);
        $language = Lookup::where('group_key', 'intake.preferred_language')->where('value', 'Sindhi')->firstOrFail();
        $this->post(route('lookups.option.toggle', $language))->assertRedirect();
        $this->post(route('intake.store'), ['complaintDepartment' => 'BISP'] + $input)
            ->assertSessionHasErrors('preferredLanguage');
        $this->post(route('lookups.option.store'), [
            'group_key' => 'case.urgency', 'value' => 'extreme', 'label' => 'Extreme',
        ])->assertSessionHasErrors('value');
        $this->assertDatabaseCount('cases', 1);
    }

    // ─── Outreach ────────────────────────────────────────────────

    public function test_outreach_rejects_future_date(): void
    {
        $hub = Hub::first();
        $this->post(route('outreach.store'), [
            'date'               => now()->addDays(5)->toDateString(),
            'hub_id'             => $hub->id,
            'type'               => 'awareness',
            'location'           => 'Community Hall',
            'facilitator'        => 'Ali Khan',
            'total_participants' => 30,
        ])->assertSessionHasErrors('date');
    }

    public function test_outreach_requires_hub_id(): void
    {
        $this->post(route('outreach.store'), [
            'date'               => now()->toDateString(),
            'type'               => 'awareness',
            'location'           => 'Community Hall',
            'facilitator'        => 'Ali Khan',
            'total_participants' => 30,
        ])->assertSessionHasErrors('hub_id');
    }

    public function test_outreach_rejects_nonexistent_hub(): void
    {
        $this->post(route('outreach.store'), [
            'date'               => now()->toDateString(),
            'hub_id'             => 'JH-FAKE-99',
            'type'               => 'awareness',
            'location'           => 'Community Hall',
            'facilitator'        => 'Ali Khan',
            'total_participants' => 30,
        ])->assertSessionHasErrors('hub_id');
    }

    // ─── Complaint ───────────────────────────────────────────────

    public function test_complaint_requires_description(): void
    {
        $this->post(route('complaints.store'), [
            'category'     => 'process',
            'severity'     => 'medium',
            'submitted_by' => 'Test User',
        ])->assertSessionHasErrors('description');
    }

    public function test_complaint_rejects_description_over_max(): void
    {
        $this->post(route('complaints.store'), [
            'description'  => str_repeat('a', 2001),
            'category'     => 'process',
            'severity'     => 'medium',
            'submitted_by' => 'Test User',
        ])->assertSessionHasErrors('description');
    }

    public function test_complaint_rejects_invalid_severity(): void
    {
        $this->post(route('complaints.store'), [
            'description'  => 'Test complaint.',
            'category'     => 'process',
            'severity'     => 'urgent',           // not in whitelist
            'submitted_by' => 'Test User',
        ])->assertSessionHasErrors('severity');
    }

    public function test_complaint_rejects_invalid_channel(): void
    {
        $this->post(route('complaints.store'), [
            'description'  => 'Test complaint.',
            'category'     => 'process',
            'severity'     => 'medium',
            'submitted_by' => 'Test User',
            'channel'      => 'email',             // not in whitelist
        ])->assertSessionHasErrors('channel');
    }

    public function test_complaint_action_requires_note(): void
    {
        $hub       = Hub::first();
        $complaint = Complaint::create([
            'complaint_uid'  => 'CMP-VAL01',
            'submitted_date' => now()->toDateString(),
            'submitted_by'   => 'Test User',
            'category'       => 'process',
            'severity'       => 'medium',
            'sla_days'       => 14,
            'description'    => 'Complaint for validation test',
            'hub_id'         => $hub->id,
            'status'         => 'open',
        ]);

        $this->post(route('complaints.action', $complaint), [])
            ->assertSessionHasErrors('note');
    }

    public function test_complaint_action_rejects_invalid_status(): void
    {
        $hub       = Hub::first();
        $complaint = Complaint::create([
            'complaint_uid'  => 'CMP-VAL02',
            'submitted_date' => now()->toDateString(),
            'submitted_by'   => 'Test User',
            'category'       => 'process',
            'severity'       => 'medium',
            'sla_days'       => 14,
            'description'    => 'Complaint for status validation',
            'hub_id'         => $hub->id,
            'status'         => 'open',
        ]);

        $this->post(route('complaints.action', $complaint), [
            'note'       => 'Update note',
            'new_status' => 'closed',    // not in whitelist (should be 'resolved')
        ])->assertSessionHasErrors('new_status');
    }

    // ─── Evidence ────────────────────────────────────────────────

    public function test_evidence_requires_title(): void
    {
        $this->post(route('evidence.store'), [
            'type'    => 'recognition',
            'summary' => 'A summary',
            'date'    => now()->toDateString(),
            'issuer'  => 'UNDP',
        ])->assertSessionHasErrors('title');
    }

    public function test_evidence_rejects_invalid_type(): void
    {
        $this->post(route('evidence.store'), [
            'type'    => 'certificate',   // not in whitelist
            'title'   => 'Test Evidence',
            'summary' => 'A summary',
            'date'    => now()->toDateString(),
            'issuer'  => 'UNDP',
        ])->assertSessionHasErrors('type');
    }

    public function test_evidence_rejects_future_date(): void
    {
        $this->post(route('evidence.store'), [
            'type'    => 'recognition',
            'title'   => 'Test Evidence',
            'summary' => 'A summary',
            'date'    => now()->addDay()->toDateString(),
            'issuer'  => 'UNDP',
        ])->assertSessionHasErrors('date');
    }

    // ─── Feedback ────────────────────────────────────────────────

    public function test_feedback_requires_all_three_scores(): void
    {
        $this->post(route('feedback.store'), [
            'channel' => 'in-person',
        ])->assertSessionHasErrors(['score_overall', 'score_helpfulness', 'score_respect']);
    }

    public function test_feedback_rejects_score_above_5(): void
    {
        $this->post(route('feedback.store'), [
            'score_overall'     => 6,
            'score_helpfulness' => 5,
            'score_respect'     => 5,
            'channel'           => 'in-person',
        ])->assertSessionHasErrors('score_overall');
    }

    public function test_feedback_rejects_score_below_1(): void
    {
        $this->post(route('feedback.store'), [
            'score_overall'     => 0,
            'score_helpfulness' => 1,
            'score_respect'     => 1,
            'channel'           => 'in-person',
        ])->assertSessionHasErrors('score_overall');
    }

    public function test_feedback_rejects_invalid_channel(): void
    {
        $this->post(route('feedback.store'), [
            'score_overall'     => 5,
            'score_helpfulness' => 5,
            'score_respect'     => 5,
            'channel'           => 'email',   // not in whitelist
        ])->assertSessionHasErrors('channel');
    }

    // ─── Staff Training ──────────────────────────────────────────

    public function test_training_rejects_future_completed_on(): void
    {
        $staff = Staff::factory()->create(['hub_id' => Hub::first()->id, 'status' => 'active']);

        $this->post(route('staff.training', $staff), [
            'training_code' => 'SOP-CORE',
            'completed_on'  => now()->addDays(3)->toDateString(),
            'delivered_by'  => 'Trainer',
        ])->assertSessionHasErrors('completed_on');
    }

    public function test_training_rejects_expiry_before_completion(): void
    {
        $staff = Staff::factory()->create(['hub_id' => Hub::first()->id, 'status' => 'active']);

        $this->post(route('staff.training', $staff), [
            'training_code' => 'SOP-CORE',
            'completed_on'  => now()->toDateString(),
            'delivered_by'  => 'Trainer',
            'expires'       => now()->subDay()->toDateString(),   // must be after completed_on
        ])->assertSessionHasErrors('expires');
    }

    public function test_training_rejects_unknown_code(): void
    {
        $staff = Staff::factory()->create(['hub_id' => Hub::first()->id, 'status' => 'active']);

        $this->post(route('staff.training', $staff), [
            'training_code' => 'FAKE-COURSE',
            'completed_on'  => now()->toDateString(),
            'delivered_by'  => 'Trainer',
        ])->assertSessionHasErrors('training_code');
    }

    // ─── Impact Export ───────────────────────────────────────────

    public function test_impact_export_rejects_invalid_period(): void
    {
        $this->post(route('impact.export'), [
            'period'   => 'Year',            // not in whitelist
            'template' => 'program-overview',
        ])->assertSessionHasErrors('period');
    }

    public function test_impact_export_rejects_invalid_template(): void
    {
        $this->post(route('impact.export'), [
            'period'   => 'Q1',
            'template' => 'generic-report',   // not in whitelist
        ])->assertSessionHasErrors('template');
    }

    // ─── Learning ────────────────────────────────────────────────

    public function test_reflection_requires_title_description_key_learning(): void
    {
        $this->post(route('learning.reflection'), [
            'date' => now()->toDateString(),
        ])->assertSessionHasErrors(['title', 'description', 'key_learning']);
    }

    public function test_reflection_rejects_future_date(): void
    {
        $this->post(route('learning.reflection'), [
            'title'        => 'Test Reflection',
            'date'         => now()->addDays(2)->toDateString(),
            'description'  => 'Insights from the month',
            'key_learning' => 'Collaboration matters',
        ])->assertSessionHasErrors('date');
    }

    public function test_case_study_rejects_invalid_replication_potential(): void
    {
        $this->post(route('learning.case-study'), [
            'title'                 => 'Case Study',
            'narrative'             => 'The narrative text',
            'impact_statement'      => 'Positive impact',
            'replication_potential' => 'very-high',   // not in whitelist
        ])->assertSessionHasErrors('replication_potential');
    }

    public function test_case_study_requires_title_and_narrative(): void
    {
        $this->post(route('learning.case-study'), [])
            ->assertSessionHasErrors(['title', 'narrative', 'impact_statement']);
    }

    // ─── Lookup Admin ────────────────────────────────────────────

    public function test_lookup_group_rejects_invalid_key_characters(): void
    {
        $this->post(route('lookups.group.store'), [
            'group_key'   => 'My Group Key!',   // spaces/special chars not allowed
            'first_value' => 'test',
            'first_label' => 'Test',
        ])->assertSessionHasErrors('group_key');
    }

    public function test_lookup_group_rejects_duplicate_key(): void
    {
        $this->post(route('lookups.group.store'), [
            'group_key'   => 'case.urgency',   // already exists from LookupSeeder
            'first_value' => 'duplicate',
            'first_label' => 'Duplicate',
        ])->assertSessionHasErrors('group_key');
    }

    public function test_lookup_option_requires_group_key_and_value(): void
    {
        $this->post(route('lookups.option.store'), [
            'label' => 'Orphan Label',
        ])->assertSessionHasErrors(['group_key', 'value']);
    }

    public function test_lookup_reorder_requires_valid_ids(): void
    {
        $this->post(route('lookups.reorder'), [
            'group_key' => 'case.urgency',
            'order'     => [
                ['id' => 999999, 'sort_order' => 0],   // non-existent lookup id
            ],
        ])->assertSessionHasErrors('order.0.id');
    }

    // ─── Case Approve/Reject ─────────────────────────────────────

    public function test_case_reject_requires_rejection_reason(): void
    {
        $hub  = Hub::first();
        $case = CaseRecord::create([
            'case_uid'      => 'CL-VAL01',
            'case_ref'      => 'CA-VAL01',
            'hub_id'        => $hub->id,
            'name'          => 'Validation Test',
            'gender'        => 'Female',
            'age'           => 28,
            'intake_date'   => now()->toDateString(),
            'status'        => 'Pending Approval',
            'disposition'   => 'adr',
            'urgency'       => 'Medium',
            'risk'          => 'Low',
            'primary_issue' => 'Family Law',
            'consent'       => true,
            'sla_met'       => true,
        ]);

        $this->post(route('cases.reject', $case), [])
            ->assertSessionHasErrors('rejection_reason');
    }

    // ─── Helpers ─────────────────────────────────────────────────

    private function validIntakeData(): array
    {
        $hub = Hub::first();
        return [
            'hubLocation'       => $hub->id,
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
