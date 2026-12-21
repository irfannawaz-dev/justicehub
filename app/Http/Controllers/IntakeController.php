<?php

namespace App\Http\Controllers;

use App\Mail\NewCaseIntake;
use App\Models\CaseRecord;
use App\Models\Hub;
use App\Models\Lookup;
use App\Models\Staff;
use App\Models\User;
use App\Models\ServiceEncounter;
use App\Services\DashboardMetricsService;
use App\Services\LasCmsSyncService;
use App\Support\PathwayOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class IntakeController extends Controller
{
    public function create()
    {
        $user = auth()->user();

        $query = Hub::where('is_active', true)->orderBy('name');

        if (! $user->canSeeAllHubs()) {
            $query->where('id', $user->hub_id);
        }

        $hubs = $query->pluck('name', 'id'); // [hub_id => hub_name]

        // Hub → district mapping
        $hubDistricts = Hub::where('is_active', true)->pluck('district', 'id');

        // Location cascade: district → talukas, district+taluka → union councils
        $locationRows = DB::table('locations')
            ->select('district', 'taluka', 'union_council')
            ->orderBy('district')->orderBy('taluka')->orderBy('union_council')
            ->get();

        $locationData = [];
        foreach ($locationRows as $row) {
            $d  = $row->district;
            $locationData[$d] ??= ['talukas' => [], 'ucs' => []];
            $t  = $row->taluka ?: '';
            $uc = $row->union_council ?: '';
            if ($t && !in_array($t, $locationData[$d]['talukas'] ?? [])) {
                $locationData[$d]['talukas'][] = $t;
            }
            if ($uc) {
                $key = $t ?: '__none__';
                $locationData[$d]['ucs'][$key][] = $uc;
            }
        }

        // Staff list for receiving-staff dropdown — scoped to hub
        $allStaff = $this->receivingStaff($user)->get(['id', 'name', 'staff_uid', 'role', 'user_id']);

        // Auto-fill from User model directly (emp_id + designation always available)
        $defaultStaffName        = $user->name;
        $defaultStaffDesignation = $this->staffDesignation($user);

        // Lawyers for assignment — show ALL lawyers across all hubs (not filtered by hub)
        $lawyers = $this->availableLawyers()->orderBy('name')->get(['id', 'name', 'hub_id']);

        // Hub Coordinators for pathway display (Mediation / Govt / NGO / Other)
        $hubCoordinators = $this->coordinators($user);

        $pathwayOptions = PathwayOptions::byPathway();

        $complaintDepts = PathwayOptions::complaintDepartments();

        return view('intake.create', compact('hubs', 'hubDistricts', 'locationData', 'lawyers', 'allStaff', 'defaultStaffName', 'defaultStaffDesignation', 'hubCoordinators', 'pathwayOptions', 'complaintDepts'));
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $staff = $this->receivingStaff($user)->get(['name', 'staff_uid', 'role']);
        $staffNames = $staff->pluck('name')->push($user->name)->all();
        $district = is_string($request->district) ? $request->district : '';
        $talukas = DB::table('locations')->where('district', $district)->whereNotNull('taluka')
            ->where('taluka', '!=', '')->distinct()->pluck('taluka')->all();
        $tehsil = is_string($request->tehsil) ? $request->tehsil : null;
        $councils = DB::table('locations')->where('district', $district)
            ->where(fn ($query) => $query->where('taluka', $tehsil)->orWhereNull('taluka')->orWhere('taluka', ''))
            ->whereNotNull('union_council')->pluck('union_council')->all();
        $pathways = PathwayOptions::byPathway();
        $specifics = is_string($request->assignedPathway) ? $pathways[$request->assignedPathway] ?? [] : [];
        // An intake opened before the update may still post the old NGO field.
        if ($request->assignedPathway === PathwayOptions::NGO && !$request->filled('pathwaySpecific') && $request->filled('pathwayNgoName')) {
            $request->merge(['pathwaySpecific' => $request->input('pathwayNgoName')]);
        }
        $departments = is_string($request->pathwaySpecific) ? PathwayOptions::departmentsFor($request->pathwaySpecific) : [];
        $needsLawyer = in_array($request->assignedPathway, CaseRecord::COURT_PATHWAYS, true)
            && $request->pathwaySpecific === 'Justice Hub Lawyer';
        $showLawyer = $needsLawyer || ($request->assignedPathway === 'Legal Advice / Consultation' && $request->pathwaySpecific === 'Justice Hub Lawyer');
        $reasons = Lookup::selectOptions('intake.unavailable_reason');
        $reasonRule = ['bail', 'required', 'string', function ($attribute, $code, $fail) use ($reasons) {
            if (!isset($reasons[$code])) {
                $fail(__('validation.in', ['attribute' => $attribute]));
            }
        }];
        $validated = $request->validate([
            'hubLocation'       => ['required', 'string', Rule::exists('hubs', 'id')->where('is_active', true)],
            'staffReceiving'    => ['required', 'string', Rule::in($staffNames)],
            'consent'           => ['required', 'string', Lookup::activeRule('intake.consent')],
            'noConsentReason'   => [Rule::requiredIf($request->consent === Lookup::CONSENT_NO), 'nullable', 'string', 'max:2000'],
            'heardAboutUs'      => ['required', 'string', Lookup::activeRule('intake.referral_source')],
            'govtReferralDept'  => ['exclude_unless:heardAboutUs,Government Department', 'nullable', 'string', Lookup::activeRule('intake.govt_referral')],
            'ngoReferralOrg'    => ['exclude_unless:heardAboutUs,NGO / CSO / NPO', 'nullable', 'string', Lookup::activeRule('intake.ngo_referral')],
            'paralegalName'     => 'exclude_unless:heardAboutUs,Paralegal|required|string|max:255',
            'heardAboutUsOther' => 'exclude_unless:heardAboutUs,Other - please specify|required|string|max:255',
            'referralType'      => 'nullable|in:Incoming,Outgoing',
            'referralContactPerson' => 'nullable|string|max:255',
            'fullName'          => 'required|string|max:255',
            'fatherHusbandName' => 'required|string|max:255',
            'gender'            => ['required', 'string', Lookup::activeRule('intake.gender')],
            'genderOther'       => 'exclude_unless:gender,Other|nullable|string|max:255',
            'age'               => 'required|integer|min:0|max:120',
            'maritalStatus'     => ['required', 'string', Lookup::activeRule('intake.marital_status')],
            'religion'          => ['required', 'string', Lookup::activeRule('intake.religion')],
            'educationLevel'    => ['required', 'string', Lookup::activeRule('intake.education_level')],
            'monthlyIncome'     => ['required', 'string', Lookup::activeRule('intake.income_bracket')],
            'disabilityStatus'  => ['required', 'string', Lookup::activeRule('intake.disability_status')],
            'cnicUnknownChk'    => 'sometimes|accepted',
            'contactUnknownChk' => 'sometimes|accepted',
            'cnicUnavailableReason' => $request->boolean('cnicUnknownChk') ? $reasonRule : 'exclude',
            'contactUnavailableReason' => $request->boolean('contactUnknownChk') ? $reasonRule : 'exclude',
            'cnic'              => $request->boolean('cnicUnknownChk') ? 'prohibited' : 'nullable|string|digits:13',
            'primaryContact'    => $request->boolean('contactUnknownChk') ? 'prohibited' : 'required|string|digits:11',
            'alternativeContact' => 'nullable|string|digits:11',
            'tehsil'            => [$talukas ? 'required' : 'nullable', 'string', Rule::in($talukas)],
            'district'          => 'required|string|exists:locations,district',
            'unionCouncil'      => ['nullable', 'string', Rule::in($councils)],
            'preferredLanguage' => ['required', 'string', Lookup::activeRule('intake.preferred_language')],
            'preferredLanguageOther' => 'exclude_unless:preferredLanguage,Other|nullable|string|max:255',
            'category'          => ['required', 'string', Lookup::activeRule('case.primary_issue')],
            'urgencyLevel'      => ['required', 'string', Lookup::activeRule('case.urgency'), Rule::enum(\App\Enums\UrgencyLevel::class)],
            'issueDescription'  => 'required|string|max:2000',
            'assignedPathway'   => ['required', 'string', Rule::in(array_keys($pathways))],
            'pathwaySpecific'   => [$specifics ? 'required' : 'nullable', 'string', Rule::in(array_column($specifics, 'value'))],
            'pathwaySpecificOther' => 'exclude_unless:pathwaySpecific,Other|nullable|string|max:255',
            'complaintDepartment' => $departments ? ['required', 'string', Rule::in(array_keys($departments))] : 'exclude',
            'assignedLawyer' => $showLawyer ? [$needsLawyer ? 'required' : 'nullable', 'integer', Rule::in($this->availableLawyers()->pluck('id'))] : 'exclude',
            'pathwayOtherDetails' => 'exclude_unless:assignedPathway,Other|required|string|max:2000',
        ]);

        // Hub-scoped users can only create cases at their own hub
        $hubId = auth()->user()->canSeeAllHubs()
            ? $request->hubLocation
            : auth()->user()->hub_id;
        $receiver = $staff->firstWhere('name', '===', $request->staffReceiving);
        $request->merge([
            'assignedCoordinator' => $this->coordinators($user)->get($hubId),
            'staffDesignation' => $request->staffReceiving === $user->name || !$receiver
                ? $this->staffDesignation($user)
                : trim($receiver->staff_uid . ' - ' . $receiver->role, ' -'),
        ]);

        $details = match ($request->heardAboutUs) {
            'Government Department' => ['govt_referral_dept' => $request->govtReferralDept],
            'NGO / CSO / NPO' => ['ngo_referral_org' => $request->ngoReferralOrg],
            'Paralegal' => ['paralegal_name' => $request->paralegalName],
            'Other - please specify' => ['referral_source_other' => $request->heardAboutUsOther],
            default => [],
        };
        if ($request->preferredLanguage === 'Other') {
            $details['language_other'] = $request->preferredLanguageOther;
        }
        if ($showLawyer && $request->filled('assignedLawyer')) {
            $details['intake_lawyer_id'] = (int) $request->assignedLawyer;
        }
        // Keep the code and the label shown at intake, even if Settings changes later.
        foreach (['cnic', 'contact'] as $field) {
            $code = $validated[$field.'UnavailableReason'] ?? null;
            if ($code !== null) {
                $details[$field.'_unavailable_reason'] = $code;
                $details[$field.'_unavailable_reason_label'] = $reasons[$code];
            }
        }
        $details = array_filter($details, fn ($value) => filled($value));

        // Generate case UID — LAS-{District}-{per_hub_sequence}
        $hub = \App\Models\Hub::find($hubId);
        $district = str_replace(' ', '-', $hub->district ?? $hubId);
        $prefix = 'LAS-' . $district . '-';

        // Find the highest existing sequence for this prefix across ALL hubs
        // (avoids cross-hub collisions and stale hub_id mismatches)
        $allUids = CaseRecord::where('case_uid', 'LIKE', $prefix . '%')
            ->pluck('case_uid');

        $maxSeq = $allUids->map(function ($uid) use ($prefix) {
            $tail = substr($uid, strlen($prefix));
            return is_numeric($tail) ? (int) $tail : 0;
        })->max() ?? 0;

        $maxSeq++;
        $caseUid = $prefix . $maxSeq;
        $caseRef = 'LAS-' . $district . '-REF-' . $maxSeq;
        $encounterId = 'SE-' . str_pad(rand(10000, 99999), 5, '0', STR_PAD_LEFT);

        // Retry loop handles MySQL query-cache stale reads that cause duplicate-key errors
        $case = null;
        $attempt = 0;
        while ($case === null && $attempt < 10) {
            $attempt++;
            try {
                $case = DB::transaction(function () use ($request, $caseUid, $caseRef, $encounterId, $hubId, $departments, $details) {
                    $case = CaseRecord::create([
                'case_uid'           => $caseUid,
                'case_ref'           => $caseRef,
                'encounter_id'       => $encounterId,
                'hub_id'             => $hubId,
                'name'               => $request->fullName,
                'father_husband_name'=> $request->fatherHusbandName,
                'gender'             => $request->gender,
                'gender_other'       => $request->gender === 'Other' ? $request->genderOther : null,
                'age'                => $request->age,
                'cnic'               => $request->boolean('cnicUnknownChk') ? null : $request->cnic,
                'marital_status'     => $request->maritalStatus,
                'religion'           => $request->religion,
                'education_level'    => $request->educationLevel,
                'occupation'         => $request->occupation,
                'income_bracket'     => $request->monthlyIncome,
                'disability_status'  => $request->disabilityStatus,
                'primary_contact'    => $request->boolean('contactUnknownChk') ? null : $request->primaryContact,
                'alternative_contact'=> $request->alternativeContact,
                'full_address'       => $request->fullAddress,
                'union_council'      => $request->unionCouncil,
                'tehsil'             => $request->tehsil,
                'district'           => $request->district,
                'language'           => $request->preferredLanguage,
                'intake_date'        => now()->toDateString(),
                'intake_time'        => now()->format('H:i'),
                'mode'               => 'Walk-in',
                'source'             => 'Self',
                'referral_source'         => $request->heardAboutUs,
                'meta'               => $details ?: null,
                'referral_type'           => $request->referralType,
                'referral_contact_person' => $request->referralContactPerson,
                'consent'            => $request->consent === Lookup::CONSENT_YES,
                'no_consent_reason'  => $request->consent === Lookup::CONSENT_NO ? $request->noConsentReason : null,
                'returning_client'   => $request->repeatClient === 'Repeat',
                'staff_receiving'    => $request->staffReceiving,
                'staff_designation'  => $request->staffDesignation,
                'primary_issue'      => $request->category,
                'issue_description'  => $request->issueDescription,
                'urgency'            => $request->urgencyLevel,
                'status'             => 'Active',
                'risk'               => 'Low',
                'sla_met'            => true,
                'assigned_pathway'   => $request->assignedPathway,
                'pathway_specific'   => $request->pathwaySpecific,
                'pathway_specific_other' => $request->pathwaySpecific === 'Other' ? $request->pathwaySpecificOther : null,
                'pathway_govt_dept'  => $request->assignedPathway === PathwayOptions::GOVERNMENT ? $request->pathwaySpecific : null,
                'pathway_ngo_name'   => $request->assignedPathway === PathwayOptions::NGO ? $request->pathwaySpecific : null,
                'pathway_other_details' => $request->assignedPathway === 'Other' ? $request->pathwayOtherDetails : null,
                'complaint_department' => $departments ? $request->complaintDepartment : null,
                'is_gbv'             => str_contains(strtolower($request->category ?? ''), 'gbv'),
                'is_child'           => is_numeric($request->age) && (int)$request->age < 18,
                'is_minority'        => !empty($request->religion) && $request->religion !== 'Muslim',
                'is_disability'      => $request->disabilityStatus === 'Yes',
                'is_underserved'     => in_array($request->monthlyIncome, ['Less than 30,000', '30,000 - 60,000']),
                'assigned_to'        => $this->resolveAssignedTo($request),
                'assigned_staff_id'  => (in_array($request->assignedPathway, ['Court Representation', 'Representation in Court', 'Legal Advice / Consultation'], true) && $request->pathwaySpecific === 'Justice Hub Lawyer' && $request->assignedLawyer)
                                        ? \App\Models\Staff::where('user_id', $request->assignedLawyer)->value('id')
                                        : null,
                'last_update'        => now()->toDateString(),
            ]);

            // Insert pathway pivot
            DB::table('case_pathway')->insert([
                'case_id' => $case->id,
                'pathway_value' => $request->assignedPathway,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Create initial service encounter
            ServiceEncounter::create([
                'case_id'      => $case->id,
                'date'         => now()->toDateString(),
                'type'         => 'Intake',
                'performed_by' => $request->staffReceiving,
                'note'         => 'Client registered via intake form. Referral source: ' . $request->heardAboutUs . '.',
            ]);

            return $case;
                }); // end DB::transaction
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                // Duplicate case_uid (MySQL query-cache stale read) — try next sequence
                $maxSeq++;
                $caseUid = $prefix . $maxSeq;
                $caseRef = 'LAS-' . $district . '-REF-' . $maxSeq;
            } catch (\PDOException $e) {
                if ($e->getCode() === '23000') {
                    $maxSeq++;
                    $caseUid = $prefix . $maxSeq;
                    $caseRef = 'LAS-' . $district . '-REF-' . $maxSeq;
                } else {
                    throw $e;
                }
            }
        } // end while retry loop

        if ($case === null) {
            \Log::error("IntakeController: failed to generate unique case_uid after 10 attempts for prefix {$prefix}");
            return back()->withInput()->withErrors(['case_uid' => 'Could not generate a unique Case ID. Please try again.']);
        }

        // Flush dashboard cache so new case appears immediately
        DashboardMetricsService::flush($hubId);
        DashboardMetricsService::flush('all');

        // Notify assigned user (in-app)
        if ($case && ($assignedUser = $case->getAssignedUser())) {
            try {
                $assignedUser->notify(new \App\Notifications\CaseNotification(
                    title:      "New case assigned — {$case->case_uid}",
                    message:    "A new case has been assigned to you. Client: {$case->name}. Pathway: {$case->assigned_pathway}. Urgency: {$case->urgency->value}.",
                    actionText: 'View Case',
                    actionUrl:  route('cases.show', $case),
                    type:       'assigned',
                ));
            } catch (\Exception $e) {
                \Log::warning("Intake notification failed for {$case->case_uid}: " . $e->getMessage());
            }
        }

        // Send intake email to assigned user + CC hub coordinator + justice.hub@las.org.pk
        $emailError = null;
        if ($case) {
            try {
                $case->load('hub');
                $mailable = new NewCaseIntake($case);
                $assignedUser = $case->getAssignedUser();

                // Hub coordinator for this case's hub
                $coordinator = \App\Models\User::where('role', 'hub-coordinator')
                    ->where('hub_id', $case->hub_id)
                    ->whereNotNull('email')
                    ->first();

                // Build CC list
                $ccList = ['justice.hub@las.org.pk'];
                if ($coordinator && $coordinator->email && $coordinator->email !== ($assignedUser->email ?? '')) {
                    $ccList[] = $coordinator->email;
                }

                if ($assignedUser && $assignedUser->email) {
                    Mail::to($assignedUser->email)
                        ->cc($ccList)
                        ->send($mailable);
                } else {
                    Mail::to('justice.hub@las.org.pk')
                        ->cc(array_filter($ccList, fn($e) => $e !== 'justice.hub@las.org.pk'))
                        ->send($mailable);
                }
            } catch (\Exception $e) {
                $emailError = $e->getMessage();
                \Log::error('Intake email failed for ' . $case->case_uid . ': ' . $emailError);

                // Notify all Head users via in-app notification (database only, not mail)
                try {
                    \App\Models\User::where('role', 'head')->get()->each(function ($admin) use ($case, $emailError) {
                        $admin->notify(
                            (new \App\Notifications\CaseNotification(
                                title:   "Email delivery failed — {$case->case_uid}",
                                message: "The intake notification email for case {$case->case_uid} (client: {$case->name}) could not be sent. Error: {$emailError}",
                                type:    'info',
                            ))->onConnection('sync')->onQueue('default')
                        );
                    });
                } catch (\Exception $ne) {
                    \Log::warning("Intake email-failure admin notification also failed: " . $ne->getMessage());
                }
            }
        }

        // LAS CMS: Create a draft interview for new Court Representation intakes
        if ($case && in_array($case->assigned_pathway, ['Court Representation', 'Representation in Court'], true)) {
            try {
                $sync = new LasCmsSyncService();
                $sync->pushCase($case);
            } catch (\Exception $e) {
                \Log::warning("LasCMS: Push failed for {$caseUid}: " . $e->getMessage());
            }
        }

        $redirect = redirect()->route('cases.index')
            ->with('success', "Intake registered successfully. Case ID: {$caseUid}")
            ->with('open_slip', route('cases.slip', $case));
        if ($emailError) {
            $redirect->with('warning', "Notification email could not be sent. Admins have been alerted.");
        }
        return $redirect;
    }

    private function availableLawyers(): \Illuminate\Database\Eloquent\Builder
    {
        return User::where('role', 'lawyer')->where('is_active', true)->where('is_ghost', false);
    }

    private function staffDesignation(User $user): string
    {
        $role = $user->role instanceof \App\Enums\UserRole ? $user->role->label() : (string) $user->role;
        return trim(($user->emp_id ?? '') . ' - ' . ($user->designation ?? $role), ' -');
    }

    private function receivingStaff(User $user): \Illuminate\Database\Eloquent\Builder
    {
        return Staff::active()
            ->when(!$user->canSeeAllHubs(), fn ($query) => $query->where('hub_id', $user->hub_id))
            ->when($user->isLawyer() || $user->isCourtClerk(), fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('name');
    }

    private function coordinators(User $user): \Illuminate\Support\Collection
    {
        return User::where('role', 'hub-coordinator')->where('is_active', true)
            ->when(!$user->canSeeAllHubs(), fn ($query) => $query->where('hub_id', $user->hub_id))
            ->orderBy('name')->orderBy('id')->pluck('name', 'hub_id');
    }

    private function resolveAssignedTo(\Illuminate\Http\Request $request): string
    {
        $pathway  = $request->assignedPathway;
        $specific = $request->pathwaySpecific;

        // Lawyer assignment
        if (in_array($pathway, ['Court Representation', 'Representation in Court', 'Legal Advice / Consultation'])
            && $specific === 'Justice Hub Lawyer'
            && $request->assignedLawyer) {
            return \App\Models\User::find($request->assignedLawyer)?->name ?? $request->staffReceiving;
        }

        // Hub Coordinator assignment
        $coordinatorPathways = ['Mediation', 'ADR / Dispute Resolution Support', 'Government Department / Public Institution', 'Civil Society / NGO / CSO / NPO', 'Other'];
        if (in_array($pathway, $coordinatorPathways) && $request->filled('assignedCoordinator')) {
            return $request->assignedCoordinator;
        }

        return $request->staffReceiving;
    }
}
