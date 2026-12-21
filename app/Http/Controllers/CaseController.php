<?php

namespace App\Http\Controllers;

use App\Models\CaseRecord;
use App\Models\Hub;
use App\Models\Lookup;
use App\Support\PathwayOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CaseController extends Controller
{
    public function index(Request $request)
    {
        // ── Base query with ALL active filters applied ──
        $user = $request->user();

        // For non-global roles, always enforce their own hub_id — never trust request param
        $hubId = $user->canSeeAllHubs()
            ? $request->input('_active_hub')
            : $user->hub_id;

        $base = CaseRecord::query()->forHub($hubId);

        // Role-based case filtering
        if ($user->isLawyer()) {
            $base->where('assigned_to', $user->name)
                 ->whereNotIn('assigned_pathway', [
                     'Mediation',
                     'ADR / Dispute Resolution Support',
                 ]);
        }
        if ($user->isCourtClerk()) {
            $base->where(fn($q) => $q
                ->where('disposition', 'litigation')
                ->orWhereIn('assigned_pathway', ['Representation in Court', 'Court Representation'])
            );
        }
        if ($user->isLitigationManager()) {
            $base->whereIn('assigned_pathway', ['Representation in Court', 'Court Representation']);
        }
        if ($user->isMediationManager()) {
            $base->where('assigned_pathway', 'Mediation');
        }

        if ($request->filled('hub') && $request->hub !== 'all') {
            $base->where('hub_id', $request->hub);
        }
        if ($request->filled('district') && $request->district !== 'all') {
            $base->where('district', $request->district);
        }
        if ($request->filled('pathway') && $request->pathway !== 'all') {
            $pw = $request->pathway;
            $base->where(function ($q) use ($pw) {
                if ($pw === 'mediation') {
                    $q->where('assigned_pathway', 'Mediation');
                } elseif ($pw === 'adr') {
                    $q->adrPathway();
                } elseif ($pw === 'court') {
                    $q->whereIn('assigned_pathway', ['Court Representation', 'Representation in Court']);
                } elseif ($pw === 'referred') {
                    $q->referredPathway();
                } elseif ($pw === 'legal_advice') {
                    $q->where('assigned_pathway', 'Legal Advice / Consultation');
                } elseif ($pw === 'info_awareness') {
                    $q->where('assigned_pathway', 'Information & Awareness');
                } else {
                    $q->where('assigned_pathway', $pw);
                }
            });
        }
        if ($request->filled('search')) {
            $s = $request->search;
            $base->where(function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                  ->orWhere('case_uid', 'like', "%{$s}%")
                  ->orWhere('primary_issue', 'like', "%{$s}%")
                  ->orWhere('assigned_pathway', 'like', "%{$s}%")
                  ->orWhere('district', 'like', "%{$s}%");
            });
        }

        // ── Unfiltered base (only hub scope) for pathway + disposition counts ──
        $hubBase = CaseRecord::query()->forHub($hubId); // $hubId already role-enforced above
        if ($user->isLawyer()) {
            $hubBase->where('assigned_to', $user->name)
                    ->whereNotIn('assigned_pathway', ['Mediation', 'ADR / Dispute Resolution Support']);
        }
        if ($user->isLitigationManager()) {
            $hubBase->whereIn('assigned_pathway', ['Representation in Court', 'Court Representation']);
        }
        if ($user->isMediationManager()) {
            $hubBase->where('assigned_pathway', 'Mediation');
        }
        if ($user->isCourtClerk()) {
            $hubBase->where(fn($q) => $q
                ->where('disposition', 'litigation')
                ->orWhereIn('assigned_pathway', ['Representation in Court', 'Court Representation'])
            );
        }
        if ($request->filled('hub') && $request->hub !== 'all') {
            $hubBase->where('hub_id', $request->hub);
        }

        // Disposition counts — derived from assigned_pathway when disposition is null
        $totalAll = (clone $hubBase)->count();

        $litigationPathways = ['Court Representation', 'Representation in Court'];
        $adrPathways        = ['Mediation', CaseRecord::ADR_PATHWAY];
        $referredPathways   = CaseRecord::REFERRED_PATHWAYS;
        $advicePathways     = ['Legal Advice / Consultation', 'Information & Awareness'];

        $dispositionCounts = [
            'all'         => $totalAll,
            'advice-only' => (clone $hubBase)->where(fn($q) => $q->where('disposition', 'advice-only')->orWhere(fn($q2) => $q2->whereNull('disposition')->whereIn('assigned_pathway', $advicePathways)))->count(),
            'litigation'  => (clone $hubBase)->where(fn($q) => $q->where('disposition', 'litigation')->orWhere(fn($q2) => $q2->whereNull('disposition')->whereIn('assigned_pathway', $litigationPathways)))->count(),
            'adr'         => (clone $hubBase)->adrDisposition()->count(),
            'referred'    => (clone $hubBase)->referredDisposition()->count(),
            'pending'     => (clone $hubBase)->where(fn($q) => $q->whereNull('disposition')->orWhere('disposition', ''))->whereNotIn('assigned_pathway', array_merge($litigationPathways, $adrPathways, $referredPathways, $advicePathways))->count(),
        ];

        // Service pathway counts — matching actual lookup values stored in DB
        $hubCaseIds = (clone $hubBase)->pluck('id');
        $courtCases = (clone $hubBase)->whereIn('assigned_pathway', ['Court Representation', 'Representation in Court']);
        $courtConnectedCount = (clone $courtCases)->lasConnected()->count();

        $pathwayCounts = [
            'legal_advice'  => (clone $hubBase)->where('assigned_pathway', 'Legal Advice / Consultation')->count(),
            'mediation'     => (clone $hubBase)->where('assigned_pathway', 'Mediation')->count(),
            'adr'           => (clone $hubBase)->adrPathway()->count(),
            'court'         => (clone $hubBase)->whereIn('assigned_pathway', ['Court Representation', 'Representation in Court'])->count(),
            'court_in_cms'  => $courtConnectedCount,
            'court_not_cms' => (clone $courtCases)->count() - $courtConnectedCount,
            'referred'      => (clone $hubBase)->referredPathway()->count(),
            'info_awareness'=> (clone $hubBase)->where('assigned_pathway', 'Information & Awareness')->count(),
        ];

        // Include the selected ADR or Referred disposition in its cohort totals too.
        if ($request->disposition === 'adr') {
            $base->adrDisposition();
        } elseif ($request->disposition === 'referred') {
            $base->referredDisposition();
        }

        // ── Cohort & status counts from filtered base ──
        $totalFiltered = (clone $base)->count();
        $cmsConnectedCount = (clone $base)->lasConnected()->count();

        $counts = [
            'total'      => $totalFiltered,
            'pending'    => (clone $base)->where('status', 'Pending Approval')->count(),
            'female'     => (clone $base)->where('gender', 'Female')->count(),
            'male'       => (clone $base)->where('gender', 'Male')->count(),
            'minority'   => (clone $base)->where('is_minority', true)->count(),
            'disability' => (clone $base)->where('is_disability', true)->count(),
            'gbv'        => (clone $base)->where('is_gbv', true)->count(),
            'child'      => (clone $base)->where('is_child', true)->count(),
            'high_risk'  => (clone $base)->whereIn('urgency', ['High', 'Immediate'])->count(),
            'sla_breach' => (clone $base)->where('sla_met', false)->count(),
            'underserved'=> (clone $base)->where('is_underserved', true)->count(),
            'cms_connected' => $cmsConnectedCount,
            'cms_not_connected' => (clone $base)->lasNotConnected()->count(),
            'active'     => (clone $base)->where('status', 'Active')->count(),
            'closed'     => (clone $base)->whereIn('status', ['Closed', 'Settlement'])->count(),
            'safeguarding' => (clone $base)->where(function($q) {
                $q->where('is_gbv', true)->orWhere('is_child', true);
            })->count(),
        ];

        // ── Final paginated query (adds disposition + status on top of base) ──
        $query = clone $base;
        if ($request->filled('disposition') && !in_array($request->disposition, ['all', 'adr', 'referred'], true)) {
            $d = $request->disposition;
            $query->where(function($q) use ($d, $litigationPathways, $advicePathways) {
                $q->where('disposition', $d);
                // Also include cases where disposition is null but pathway implies this disposition
                $pathwayMap = [
                    'litigation'  => $litigationPathways,
                    'advice-only' => $advicePathways,
                ];
                if (isset($pathwayMap[$d])) {
                    $q->orWhere(fn($q2) => $q2->whereNull('disposition')->whereIn('assigned_pathway', $pathwayMap[$d]));
                }
            });
        }
        if ($request->filled('status') && $request->status !== 'all') {
            if ($request->status === 'active') $query->where('status', 'Active');
            elseif ($request->status === 'closed') $query->whereIn('status', ['Closed', 'Settlement']);
            elseif ($request->status === 'safeguarding') $query->where(fn($q) => $q->where('is_gbv', true)->orWhere('is_child', true));
            elseif ($request->status === 'sla') $query->where('sla_met', false);
        }
        if ($request->filled('cms_link') && $request->cms_link !== 'all') {
            if ($request->cms_link === 'connected') {
                $query->lasConnected();
            } elseif ($request->cms_link === 'not_connected') {
                $query->lasNotConnected();
            }
        }

        $cases = $query->orderByDesc('id')->paginate(config('justice_hub.per_page.cases', 25));
        $hubs = Hub::where('is_active', true)->get();

        $lookupDistricts = \App\Models\Lookup::where('group_key', 'intake.district')
            ->where('is_active', true)->orderBy('sort_order')->pluck('value')->toArray();
        $caseDistricts = CaseRecord::whereNotNull('district')->where('district', '!=', '')
            ->distinct()->pluck('district')->toArray();
        $availableDistricts = collect(array_unique(array_merge($lookupDistricts, $caseDistricts)))
            ->sort()->values()->toArray();

        return view('cases.index', compact('cases', 'counts', 'dispositionCounts', 'pathwayCounts', 'hubs', 'availableDistricts'));
    }

    public function slip(CaseRecord $case)
    {
        Gate::authorize('view', $case);

        $case->load('hub');
        $lawyerPhone = $case->getAssignedUser()?->contact_number;
        return view('cases.slip', compact('case', 'lawyerPhone'));
    }

    public function show(CaseRecord $case)
    {
        Gate::authorize('view', $case);

        $case->load(['serviceEncounters', 'documents', 'complaints', 'feedback', 'hub', 'transfers.transferredBy', 'transfers.approvedBy', 'mediationParties', 'mediationDiary', 'caseReferrals.letters', 'caseReferrals.threads', 'messages.sender']);

        // Staff eligible for reassignment (same hub, active, can write)
        $assignableUsers = \App\Models\User::where('hub_id', $case->hub_id)
            ->where('is_active', true)
            ->whereNotIn('role', ['viewer', 'me-lead', 'complaint-investigator'])
            ->orderBy('name')
            ->get(['id', 'name', 'role', 'hub_id', 'designation']);

        // All active staff across hubs (for pathway transfers to different hubs)
        $allStaff = \App\Models\User::where('is_active', true)
            ->whereNotIn('role', ['viewer', 'me-lead', 'complaint-investigator'])
            ->orderBy('hub_id')->orderBy('name')
            ->get(['id', 'name', 'role', 'hub_id', 'designation']);

        $pendingTransfer = $case->transfers->where('status', 'pending')->first();

        // ── LAS CMS Program Data (via API) ──
        $cmsData        = null;
        $cmsHistory     = collect();
        $cmsHearings    = collect();
        $cmsTimeline    = [];

        if ($case->isCourtRepresentation() && ($case->external_case_id || $case->jh_cms_interview_id || $case->cnic || data_get($case->meta, 'las_sync_flow') === 'interview')) {
            try {
                $sync    = new \App\Services\LasCmsSyncService();
                if (!$case->external_case_id) {
                    $sync->linkByCnic($case);
                }
                $apiData = $sync->fetchCaseWithHearings($case);

                if ($apiData) {
                    $cmsData = (object) [
                        'clientName'                 => $apiData['clientName']                ?? null,
                        'courtName'                  => $apiData['courtName']                 ?? null,
                        'levelOfCourt'               => $apiData['levelOfCourt']              ?? null,
                        'caseNumber'                 => $apiData['caseNumber']                ?? null,
                        'firNumber'                  => $apiData['firNumber']                 ?? null,
                        'policeStation'              => $apiData['policeStation']              ?? null,
                        'caseStage'                  => $apiData['caseStage']                 ?? null,
                        'caseStageother'             => $apiData['caseStageother']            ?? null,
                        'caseDecision'               => $apiData['caseDecision']              ?? null,
                        'caseDisposalDate'           => $apiData['caseDisposalDate']          ?? null,
                        'currentCaseStatus'          => $apiData['currentCaseStatus']         ?? null,
                        'nextHearing'                => $apiData['nextHearing']               ?? null,
                        'lawyer1'                    => $apiData['lawyer1']                   ?? null,
                        'lawyer2'                    => $apiData['lawyer2']                   ?? null,
                        'caseApprovalStatus'         => $apiData['caseApprovalStatus']        ?? null,
                        'approvalDate'               => $apiData['approvalDate']              ?? null,
                        'vakalatnamaSubmissionDate'  => $apiData['vakalatnamaSubmissionDate'] ?? null,
                        'caseFileDate'               => $apiData['caseFileDate']              ?? null,
                        'natureOfCase'               => $apiData['natureOfCase']              ?? null,
                        'typeOfCase'                 => $apiData['typeOfCase']                ?? null,
                        'mainCaseCategory'           => $apiData['mainCaseCategory']          ?? null,
                        'caseFiledUnderAct'          => $apiData['caseFiledUnderAct']         ?? null,
                        'ctcStatus'                  => $apiData['ctcStatus']                 ?? null,
                        'additionalComment'          => $apiData['additionalComment']         ?? null,
                        'caseNotFiled'               => (bool) ($apiData['case_not_filed']    ?? false),
                        'caseNotFiledReason'         => $apiData['case_not_filed_reason']     ?? null,
                        'UniqueNumber2'              => $apiData['UniqueNumber2']             ?? null,
                        'cmsUpdatedAt'               => $apiData['updated_at']                ?? null,
                    ];

                    foreach ($apiData['hearings'] ?? [] as $h) {
                        $cmsHearings->push((object) [
                            'id'            => $h['id']            ?? null,
                            'date'          => $h['date']          ?? null,
                            'nextHearing'   => $h['nextHearing']   ?? null,
                            'hearingUpdate' => $h['hearingUpdate'] ?? null,
                            'caseNumber'    => $h['caseNumber']    ?? null,
                            'created_at'    => $h['date']          ?? now(),
                        ]);
                    }
                }

                // ── Pull full audit timeline from LAS CMS ──
                $cmsTimeline = $apiData ? $sync->fetchTimeline($case) : [];

            } catch (\Exception $e) {
                \Log::warning('LAS CMS API data fetch failed for ' . $case->case_uid . ': ' . $e->getMessage());
            }
        }

        // ── Unified Activity Timeline ─────────────────────────────────────────
        $case->setRelation('serviceEncounters', $case->serviceEncounters
            ->filter(fn ($encounter) => $case->canShowCmsEncounter($encounter)));
        $timeline = collect();

        // 1. Intake
        $timeline->push([
            'type'  => 'intake',
            'icon'  => 'clipboard',
            'label' => 'Intake',
            'text'  => 'Client registered via intake form.' . ($case->referral_source ? ' Referral source: ' . $case->referral_source . '.' : ''),
            'by'    => $case->staff_receiving,
            'at'    => \Carbon\Carbon::parse($case->intake_date->toDateString() . ' ' . ($case->intake_time ?? '09:00:00')),
            'color' => 'var(--forest)',
        ]);

        // 2. Service encounters (skip "Intake" type — already shown from case fields above)
        foreach ($case->serviceEncounters->reject(fn($e) => strtolower($e->type) === 'intake') as $enc) {
            $isCmsUpdate    = $enc->type === 'LAS CMS Update';
            $isCourtHearing = $enc->type === 'Court Hearing';
            $timeline->push([
                'type'  => $isCmsUpdate ? 'cms_update' : ($isCourtHearing ? 'cms_hearing' : 'encounter'),
                'icon'  => $isCmsUpdate ? 'refresh-cw' : ($isCourtHearing ? 'scale' : 'message-square'),
                'label' => $enc->type,
                'text'  => $enc->note,
                'by'    => $enc->performed_by,
                'at'    => $enc->date->startOfDay(),
                'color' => $isCmsUpdate ? 'var(--ink-3)' : ($isCourtHearing ? 'var(--burgundy)' : 'var(--forest)'),
            ]);
        }

        // 3. Litigation stage changes
        $litLogs = \Illuminate\Support\Facades\DB::table('litigation_stage_logs')
            ->where('case_id', $case->id)->orderBy('changed_at')->get();
        $litChangerIds = $litLogs->pluck('changed_by')->filter()->unique();
        $litChangers   = \App\Models\User::whereIn('id', $litChangerIds)->get()->keyBy('id');
        foreach ($litLogs as $log) {
            $changer = $log->changed_by ? $litChangers->get($log->changed_by) : null;
            $byLabel = $changer?->name ?? ($log->changed_by == 0 ? 'System · CMS Sync' : '—');
            $timeline->push([
                'type'  => 'lit_stage',
                'icon'  => 'gavel',
                'label' => 'Litigation Stage Changed',
                'text'  => "Stage moved from «{$log->from_stage}» → «{$log->to_stage}».",
                'by'    => $byLabel,
                'at'    => \Carbon\Carbon::parse($log->changed_at),
                'color' => 'var(--burgundy)',
            ]);
        }

        // 4. ADR stage changes
        $adrLogs = \Illuminate\Support\Facades\DB::table('adr_stage_logs')
            ->where('case_id', $case->id)->orderBy('changed_at')->get();
        $adrChangerIds = $adrLogs->pluck('changed_by')->filter()->unique();
        $adrChangers   = \App\Models\User::whereIn('id', $adrChangerIds)->get()->keyBy('id');
        foreach ($adrLogs as $log) {
            $changer = $adrChangers->get($log->changed_by);
            $timeline->push([
                'type'  => 'adr_stage',
                'icon'  => 'heart-handshake',
                'label' => 'ADR Stage Changed',
                'text'  => "Stage moved from «{$log->from_stage}» → «{$log->to_stage}».",
                'by'    => $changer?->name ?? '—',
                'at'    => \Carbon\Carbon::parse($log->changed_at),
                'color' => 'var(--ochre)',
            ]);
        }

        // 5. Documents
        foreach ($case->documents as $doc) {
            $timeline->push([
                'type'  => 'document',
                'icon'  => 'file-text',
                'label' => 'Document Uploaded',
                'text'  => "{$doc->name} ({$doc->type}) — {$doc->confidentiality}",
                'by'    => $doc->added_by,
                'at'    => ($doc->added_date ?? now())->startOfDay(),
                'color' => 'var(--ochre)',
            ]);
        }

        // 6. Complaints
        foreach ($case->complaints as $complaint) {
            $timeline->push([
                'type'  => 'complaint',
                'icon'  => 'alert-triangle',
                'label' => 'Complaint Filed',
                'text'  => $complaint->description ?? $complaint->category ?? 'Complaint recorded.',
                'by'    => $complaint->is_anonymous ? 'Anonymous' : ($complaint->submitted_by ?? '—'),
                'at'    => ($complaint->submitted_date ?? now())->startOfDay(),
                'color' => 'var(--burgundy)',
            ]);
        }

        // 7. Feedback
        foreach ($case->feedback as $fb) {
            $score = $fb->score_overall ? "Overall: {$fb->score_overall}/5." : '';
            $timeline->push([
                'type'  => 'feedback',
                'icon'  => 'star',
                'label' => 'Feedback Received',
                'text'  => trim($score . ' ' . ($fb->comment ?? '')),
                'by'    => $fb->is_anonymous ? 'Anonymous' : ($fb->client_name ?? '—'),
                'at'    => ($fb->date ?? now())->startOfDay(),
                'color' => 'var(--moss)',
            ]);
        }

        // 8. Pathway approval request
        if ($case->requested_at) {
            $timeline->push([
                'type'  => 'approval_request',
                'icon'  => 'send',
                'label' => 'Pathway Approval Requested',
                'text'  => "Pathway «{$case->assigned_pathway}» submitted for manager approval.",
                'by'    => $case->pathway_manager ?? '—',
                'at'    => $case->requested_at,
                'color' => 'var(--ochre)',
            ]);
        }

        // 9. Pathway approved
        if ($case->approval_decision === 'approved' && $case->requested_at) {
            $timeline->push([
                'type'  => 'approved',
                'icon'  => 'check-circle-2',
                'label' => 'Pathway Approved',
                'text'  => "Pathway «{$case->assigned_pathway}» approved. Case set to Active.",
                'by'    => $case->pathway_manager ?? '—',
                'at'    => $case->requested_at->addMinute(),
                'color' => 'var(--moss)',
            ]);
        }

        // 10. Pathway rejected
        if ($case->rejected_at) {
            $timeline->push([
                'type'  => 'rejected',
                'icon'  => 'x-circle',
                'label' => 'Pathway Rejected',
                'text'  => $case->rejection_reason ?? 'No reason provided.',
                'by'    => $case->rejected_by ?? '—',
                'at'    => $case->rejected_at,
                'color' => 'var(--burgundy)',
            ]);
        }

        // 11. Transfers
        foreach ($case->transfers as $transfer) {
            $timeline->push([
                'type'  => 'transfer',
                'icon'  => 'arrow-right-left',
                'label' => 'Case Transfer ' . ucfirst($transfer->status),
                'text'  => "Transfer requested from hub {$transfer->from_hub_id} to {$transfer->to_hub_id}." . ($transfer->reason ? " Reason: {$transfer->reason}." : ''),
                'by'    => $transfer->transferredBy?->name ?? '—',
                'at'    => \Carbon\Carbon::parse($transfer->created_at),
                'color' => 'var(--ink-3)',
            ]);
        }

        // 12. LAS CMS — full audit timeline from /timeline API
        foreach ($cmsTimeline as $event) {
            $type    = $event['type'] ?? 'edit';
            $changes = $event['data']['changes'] ?? [];
            $data    = $event['data'] ?? [];

            // Build description text
            if ($type === 'edit' && $changes) {
                $parts = [];
                foreach ($changes as $field => $diff) {
                    $from = $diff['from'] ?? null;
                    $to   = $diff['to']   ?? null;
                    if ($from && $to) {
                        $parts[] = "{$field}: {$from} → {$to}";
                    } elseif ($to) {
                        $parts[] = "{$field}: {$to}";
                    }
                }
                $text = implode(' · ', $parts) ?: ($event['description'] ?? 'Case updated.');
            } elseif ($type === 'hearing') {
                $text = $event['description'] ?? '';
                if (!empty($data['next_hearing'])) $text .= ($text ? ' · ' : '') . "Next hearing: {$data['next_hearing']}";
            } elseif ($type === 'case_created') {
                $parts = [];
                if (!empty($data['lawyer']))   $parts[] = "Lawyer: {$data['lawyer']}";
                if (!empty($data['district'])) $parts[] = "District: {$data['district']}";
                if (!empty($data['status']))   $parts[] = "Status: {$data['status']}";
                $text = ($event['description'] ?? 'Case registered.') . ($parts ? ' · ' . implode(' · ', $parts) : '');
            } else {
                $text = $event['description'] ?? '';
            }

            $icon  = match($type) {
                'case_created'  => 'database',
                'hearing'       => 'scale',
                'case_status'   => 'check-circle-2',
                default         => 'refresh-cw',
            };
            $color = match($type) {
                'case_created'  => 'var(--forest)',
                'hearing'       => 'var(--burgundy)',
                'case_status'   => 'var(--moss)',
                default         => 'var(--ink-3)',
            };
            $label = match($type) {
                'case_created'  => 'LAS CMS — Case Created',
                'hearing'       => 'LAS CMS — Court Hearing',
                'case_status'   => 'LAS CMS — Status Change',
                default         => 'LAS CMS — Case Updated',
            };

            $timeline->push([
                'type'  => 'cms_' . $type,
                'icon'  => $icon,
                'label' => $label,
                'text'  => $text,
                'by'    => $data['created_by'] ?? (isset($event['description']) && str_starts_with($event['description'], 'Edited by ') ? substr($event['description'], 10) : 'LAS CMS'),
                'at'    => \Carbon\Carbon::parse($event['date']),
                'color' => $color,
            ]);
        }

        // Sort newest first
        $timeline = $timeline->sortByDesc('at')->values();

        // Mediation stepper step (restored from flash)
        $mstep = session('flash_mstep', 1);
        if ($case->mediationParties->where('consent_status', 'agreed')->count() > 0) {
            $mstep = max($mstep, 3);
        } elseif ($case->mediationParties->count() > 0) {
            $mstep = max($mstep, 1);
        }

        $caseReferrals = $case->caseReferrals;

        return view('cases.show', compact('case', 'assignableUsers', 'allStaff', 'pendingTransfer', 'timeline', 'cmsData', 'mstep', 'caseReferrals'));
    }

    public function verifyDocument(Request $request, \App\Models\Document $document)
    {
        $case = $document->caseRecord()->firstOrFail();
        Gate::authorize('update', $case);

        $document->update([
            'status' => 'Verified',
        ]);

        return back()->with('success', "Document {$document->document_uid} verified.");
    }

    public function setOutcome(Request $request, CaseRecord $case)
    {
        $data = $request->validate([
            'outcome' => 'required|in:Won,Partial,Lost,Withdrawn,Settlement',
        ]);

        $case->update([
            'meta' => array_merge($case->meta ?? [], [
                'outcome'     => $data['outcome'],
                'outcome_set_by' => auth()->user()->name,
                'outcome_set_at' => now()->toDateTimeString(),
            ]),
        ]);

        return back()->with('success', "Outcome set to {$data['outcome']} for {$case->case_uid}.");
    }

    public function storeDocument(Request $request, CaseRecord $case)
    {
        abort_unless($request->user()->can('cases.edit'), 403);

        $request->validate([
            'name'            => 'required|string|max:255',
            'type'            => 'required|string',
            'confidentiality' => 'required|string',
            'added_by'        => 'required|string|max:255',
            'description'     => 'nullable|string',
            'file'            => 'required|file|max:10240|mimes:pdf,jpg,jpeg,png|mimetypes:application/pdf,image/jpeg,image/png',
        ]);

        $file = $request->file('file');
        $path = $file->store('documents/' . $case->id, 'local');

        // Retry loop prevents duplicate docUid under concurrent uploads
        $docUid = null;
        $attempt = 0;
        $allDocUids = \App\Models\Document::pluck('document_uid');
        $maxNum = $allDocUids->map(function ($u) {
            $tail = substr($u, 4); // strip 'DOC-'
            return is_numeric($tail) ? (int) $tail : 0;
        })->max() ?? 1000;
        do {
            $maxNum++;
            $docUid = 'DOC-' . str_pad($maxNum, 5, '0', STR_PAD_LEFT);
        } while (\App\Models\Document::where('document_uid', $docUid)->exists() && $attempt++ < 20);

        \App\Models\Document::create([
            'document_uid'   => $docUid,
            'case_id'        => $case->id,
            'type'           => $request->type,
            'name'           => $request->name,
            'added_date'     => now()->toDateString(),
            'added_by'       => $request->added_by,
            'source'         => 'Upload',
            'status'         => 'Pending Review',
            'confidentiality'=> $request->confidentiality,
            'document_ref'   => $case->case_ref,
            'file_path'      => $path,
            'meta'           => $request->description ? ['description' => $request->description] : null,
        ]);

        return back()->with('success', "Document uploaded: {$docUid}");
    }

    public function approve(Request $request, CaseRecord $case)
    {
        abort_unless($request->user()->can('cases.approve'), 403, 'You do not have permission to approve cases.');

        $case->update([
            'approval_decision' => 'approved',
            'status' => 'Active',
        ]);

        if ($case->external_case_id) {
            try {
                (new \App\Services\LasCmsSyncService())->updateStatus($case->fresh());
            } catch (\Exception $e) {
                \Log::warning("LAS CMS sync failed on approve for {$case->case_uid}: " . $e->getMessage());
            }
        }

        try {
            if ($assignedUser = $case->getAssignedUser()) {
                $assignedUser->notify(new \App\Notifications\CaseNotification(
                    title:      "Case pathway approved — {$case->case_uid}",
                    message:    "The pathway for case {$case->case_uid} ({$case->name}) has been approved.",
                    actionText: 'View Case',
                    actionUrl:  route('cases.show', $case),
                    type:       'approved',
                ));
            }
        } catch (\Exception $e) {
            \Log::warning("Approve notification failed for {$case->case_uid}: " . $e->getMessage());
        }

        return back()->with('success', 'Case pathway approved.');
    }

    public function reject(Request $request, CaseRecord $case)
    {
        abort_unless($request->user()->can('cases.approve'), 403, 'You do not have permission to reject cases.');

        $request->validate(['rejection_reason' => 'required|string|max:1000']);
        $case->update([
            'approval_decision' => 'rejected',
            'rejection_reason' => $request->input('rejection_reason'),
            'rejected_by' => auth()->user()->name,
            'rejected_at' => now(),
            'status' => 'Rejected',
        ]);

        if ($case->external_case_id) {
            try {
                (new \App\Services\LasCmsSyncService())->updateStatus($case->fresh());
            } catch (\Exception $e) {
                \Log::warning("LAS CMS sync failed on reject for {$case->case_uid}: " . $e->getMessage());
            }
        }

        try {
            if ($assignedUser = $case->getAssignedUser()) {
                $assignedUser->notify(new \App\Notifications\CaseNotification(
                    title:      "Case pathway rejected — {$case->case_uid}",
                    message:    "The pathway for case {$case->case_uid} ({$case->name}) was rejected. Reason: {$request->input('rejection_reason')}",
                    actionText: 'View Case',
                    actionUrl:  route('cases.show', $case),
                    type:       'rejected',
                ));
            }
        } catch (\Exception $e) {
            \Log::warning("Reject notification failed for {$case->case_uid}: " . $e->getMessage());
        }

        return back()->with('success', 'Case pathway rejected.');
    }

    public function resolve(Request $request, CaseRecord $case)
    {
        $user = $request->user();
        $canResolve = $user->isHubCoordinator()
            ? ($case->assigned_to === $user->name)
            : $user->can('cases.approve');
        abort_unless($canResolve, 403, 'Only the assigned Hub Coordinator can resolve this case.');

        // Prevent re-resolving an already closed case
        abort_if(
            in_array($case->status, [\App\Enums\CaseStatus::Closed, \App\Enums\CaseStatus::Settlement]),
            403,
            'This case is already resolved.'
        );

        $isAdr = $case->assigned_pathway === 'ADR / Dispute Resolution Support';
        $data = $request->validate([
            'outcome'         => 'required|in:Won,Partial,Lost,Withdrawn,Settlement,In Favour,Against',
            'resolution_type' => $isAdr ? 'nullable|in:Closed,Settlement' : 'required|in:Closed,Settlement',
            'disposed_date'   => 'required|date',
            'resolution_note' => 'nullable|string|max:2000',
        ]);
        if ($isAdr) {
            $data['resolution_type'] = 'Closed';
        }

        $case->update([
            'status'      => $data['resolution_type'],
            'last_update' => now(),
            'meta'        => array_merge($case->meta ?? [], [
                'outcome'         => $data['outcome'],
                'disposed_date'   => $data['disposed_date'],
                'resolution_note' => $data['resolution_note'],
                'resolved_at'     => now()->toDateTimeString(),
                'resolved_by'     => auth()->user()->name,
            ]),
        ]);

        // Log as service encounter
        \App\Models\ServiceEncounter::create([
            'case_id'      => $case->id,
            'date'         => now()->toDateString(),
            'type'         => 'Case Closure',
            'performed_by' => auth()->user()->name,
            'note'         => "Case resolved: {$data['outcome']}." . ($data['resolution_note'] ? " {$data['resolution_note']}" : ''),
            'meta'         => ['outcome' => $data['outcome']],
        ]);

        // Notify assigned user and (if different) staff who received the client
        try {
            $notified = [];
            foreach (array_unique([$case->assigned_to, $case->staff_receiving]) as $name) {
                if (! $name || in_array($name, $notified)) continue;
                // No hub_id filter — Head/ProvincialLead have null hub_id and must still be found
                $targetUser = \App\Models\User::where('name', $name)->first();
                if ($targetUser) {
                    $targetUser->notify(new \App\Notifications\CaseNotification(
                        title:      "Case resolved — {$case->case_uid}",
                        message:    "Case {$case->case_uid} ({$case->name}) has been resolved as {$data['outcome']}.",
                        actionText: 'View Case',
                        actionUrl:  route('cases.show', $case),
                        type:       'resolved',
                    ));
                    $notified[] = $name;
                }
            }
        } catch (\Exception $e) {
            \Log::warning("Case resolve notification failed for {$case->case_uid}: " . $e->getMessage());
        }

        return back()->with('success', "Case resolved as {$data['outcome']}.");
    }

    public function reassign(Request $request, CaseRecord $case)
    {
        abort_unless($request->user()->can('cases.edit'), 403);

        $isPathway = $request->input('transfer_type') === 'pathway';
        $pathways = $isPathway ? PathwayOptions::byPathway() : [];
        $specifics = is_string($request->to_pathway) ? $pathways[$request->to_pathway] ?? [] : [];

        $data = $request->validate([
            'transfer_type'       => 'required|in:staff,pathway',
            'to_assignee'         => 'required|string|max:150',
            'to_pathway'          => $isPathway ? ['required', 'string', 'max:255', Rule::in(array_keys($pathways))] : 'exclude',
            'to_pathway_specific' => $isPathway ? [$specifics ? 'required' : 'nullable', 'string', 'max:255', Rule::in(array_column($specifics, 'value'))] : 'exclude',
            'transfer_date'       => 'required|date',
            'reason'              => 'required|string|min:10|max:1000',
        ]);

        // Block if a pending transfer already exists
        if ($case->transfers()->where('status', 'pending')->exists()) {
            return back()->with('error', 'A transfer request is already pending approval for this case.');
        }

        $transfer = \App\Models\CaseTransfer::create([
            'case_id'              => $case->id,
            'transfer_type'        => $data['transfer_type'],
            'from_assignee'        => $case->assigned_to ?? 'Unassigned',
            'to_assignee'          => $data['to_assignee'],
            'from_pathway'         => $case->assigned_pathway,
            'to_pathway'           => $data['to_pathway'] ?? null,
            'to_pathway_specific'  => $data['to_pathway_specific'] ?? null,
            'transferred_by'       => $request->user()->id,
            'transfer_date'        => $data['transfer_date'],
            'reason'               => $data['reason'],
            'status'               => 'pending',
        ]);

        // Log on timeline
        $logNote = $isPathway
            ? "Pathway transfer requested: {$case->assigned_pathway} → {$data['to_pathway']}, staff {$transfer->from_assignee} → {$data['to_assignee']}. Reason: {$data['reason']}"
            : "Staff reassignment requested: {$transfer->from_assignee} → {$data['to_assignee']}. Reason: {$data['reason']}";

        \App\Models\ServiceEncounter::create([
            'case_id'      => $case->id,
            'date'         => now()->toDateString(),
            'type'         => 'Transfer Request',
            'performed_by' => $request->user()->name,
            'note'         => $logNote,
        ]);

        // Notify Head / approvers — Heads have null hub_id so query them separately
        $approvers = \App\Models\User::where(function ($q) use ($case) {
                $q->whereIn('role', ['head', 'provincial-lead'])
                  ->orWhere(function ($q2) use ($case) {
                      $q2->where('role', 'hub-coordinator')->where('hub_id', $case->hub_id);
                  });
            })
            ->where('id', '!=', $request->user()->id)
            ->get();

        $notifMsg = $isPathway
            ? "{$request->user()->name} requested pathway transfer for {$case->case_uid}: {$case->assigned_pathway} → {$data['to_pathway']}, assign to {$data['to_assignee']}. Reason: {$data['reason']}"
            : "{$request->user()->name} requested reassignment of {$case->case_uid} from {$transfer->from_assignee} to {$data['to_assignee']}. Reason: {$data['reason']}";

        foreach ($approvers as $approver) {
            $approver->notify(new \App\Notifications\CaseNotification(
                title:      "Transfer request — {$case->case_uid}",
                message:    $notifMsg,
                actionText: 'Review Case',
                actionUrl:  route('cases.show', $case),
                type:       'updated',
            ));
        }

        return back()->with('success', 'Transfer request submitted. Awaiting approval.');
    }

    public function approveTransfer(Request $request, CaseRecord $case, \App\Models\CaseTransfer $transfer)
    {
        abort_unless($transfer->case_id === $case->id, 404);
        abort_unless($request->user()->can('cases.approve'), 403);

        // Settings may have changed while this transfer was awaiting approval.
        if ($transfer->transfer_type === 'pathway') {
            $specifics = PathwayOptions::byPathway()[$transfer->to_pathway] ?? null;
            if ($specifics === null || (filled($transfer->to_pathway_specific)
                && !in_array($transfer->to_pathway_specific, array_column($specifics, 'value'), true))) {
                return back()->with('error', 'The requested pathway is no longer available. Reject the request and select an active pathway for a new transfer.');
            }
        }

        $data = $request->validate([
            'approval_note' => 'nullable|string|max:500',
        ]);

        $transfer->update([
            'status'        => 'approved',
            'approved_by'   => $request->user()->id,
            'decided_at'    => now(),
            'approval_note' => $data['approval_note'] ?? null,
        ]);

        // Actually reassign the case
        $updateData = [
            'assigned_to' => $transfer->to_assignee,
            'last_update' => now()->toDateString(),
        ];

        // If pathway transfer, also update the pathway
        if ($transfer->transfer_type === 'pathway' && $transfer->to_pathway) {
            $updateData['assigned_pathway']   = $transfer->to_pathway;
            $updateData['pathway_specific']   = $transfer->to_pathway_specific;
            $updateData['pathway_govt_dept']  = $transfer->to_pathway === PathwayOptions::GOVERNMENT ? $transfer->to_pathway_specific : null;
            $updateData['pathway_ngo_name']   = $transfer->to_pathway === PathwayOptions::NGO ? $transfer->to_pathway_specific : null;
        }

        $case->update($updateData);

        // Log on timeline
        $logNote = $transfer->transfer_type === 'pathway'
            ? "Pathway transfer approved. {$transfer->from_pathway} → {$transfer->to_pathway}, staff {$transfer->from_assignee} → {$transfer->to_assignee}."
            : "Transfer approved. Case reassigned from {$transfer->from_assignee} to {$transfer->to_assignee}.";

        \App\Models\ServiceEncounter::create([
            'case_id'      => $case->id,
            'date'         => now()->toDateString(),
            'type'         => 'Transfer Approved',
            'performed_by' => $request->user()->name,
            'note'         => $logNote . (!empty($data['approval_note']) ? " Note: {$data['approval_note']}" : ''),
        ]);

        // Notify old and new assignee
        $notifMsg = $transfer->transfer_type === 'pathway'
            ? "Case {$case->case_uid} transferred: {$transfer->from_pathway} → {$transfer->to_pathway}, assigned to {$transfer->to_assignee}."
            : "Case {$case->case_uid} reassigned from {$transfer->from_assignee} to {$transfer->to_assignee}.";

        foreach ([$transfer->from_assignee, $transfer->to_assignee] as $name) {
            $target = \App\Models\User::where('name', $name)->first();
            if ($target) {
                $target->notify(new \App\Notifications\CaseNotification(
                    title:      "Case transfer approved — {$case->case_uid}",
                    message:    $notifMsg,
                    actionText: 'View Case',
                    actionUrl:  route('cases.show', $case),
                    type:       'assigned',
                ));
            }
        }

        $successMsg = $transfer->transfer_type === 'pathway'
            ? "Transfer approved. Case moved to {$transfer->to_pathway} and assigned to {$transfer->to_assignee}."
            : "Transfer approved. Case reassigned to {$transfer->to_assignee}.";

        return back()->with('success', $successMsg);
    }

    public function rejectTransfer(Request $request, CaseRecord $case, \App\Models\CaseTransfer $transfer)
    {
        abort_unless($transfer->case_id === $case->id, 404);
        abort_unless($request->user()->can('cases.approve'), 403);

        $data = $request->validate([
            'approval_note' => 'required|string|min:5|max:500',
        ]);

        $transfer->update([
            'status'        => 'rejected',
            'approved_by'   => $request->user()->id,
            'decided_at'    => now(),
            'approval_note' => $data['approval_note'],
        ]);

        // Log on timeline
        \App\Models\ServiceEncounter::create([
            'case_id'      => $case->id,
            'date'         => now()->toDateString(),
            'type'         => 'Transfer Rejected',
            'performed_by' => $request->user()->name,
            'note'         => "Transfer request rejected. Reason: {$data['approval_note']}",
        ]);

        // Notify requester
        $requester = $transfer->transferredBy;
        if ($requester) {
            $requester->notify(new \App\Notifications\CaseNotification(
                title:      "Transfer request rejected — {$case->case_uid}",
                message:    "Your transfer request for {$case->case_uid} was rejected. Reason: {$data['approval_note']}",
                actionText: 'View Case',
                actionUrl:  route('cases.show', $case),
                type:       'rejected',
            ));
        }

        return back()->with('error', 'Transfer request rejected.');
    }

    // ── Referral: create ─────────────────────────────────────────────────────
    public function storeReferral(Request $request, CaseRecord $case)
    {
        abort_unless($request->user()->can('cases.edit'), 403);

        $data = $request->validate([
            'referred_to'          => 'required|string|max:255',
            'referral_date'        => 'required|date',
            'reason'               => 'nullable|string|max:2000',
            'referred_by'          => 'nullable|string|max:255',
            'filing_status'        => 'nullable|in:Filed,Not Filed',
            'tracking_number'      => 'nullable|string|max:255',
            'filing_justification' => 'nullable|string|max:2000',
        ]);

        $data['case_id']     = $case->id;
        $data['status']      = 'Active';
        $data['referred_by'] = $data['referred_by'] ?? auth()->user()->name;

        // Clear irrelevant field based on filing status
        if (($data['filing_status'] ?? null) === 'Filed') {
            $data['filing_justification'] = null;
        } elseif (($data['filing_status'] ?? null) === 'Not Filed') {
            $data['tracking_number'] = null;
        }

        \App\Models\CaseReferral::create($data);

        return redirect()->route('cases.show', $case)
            ->with('success', 'Referral created.')
            ->with('activeTab', 'referrals');
    }

    // ── Referral: update focal person ────────────────────────────────────────
    public function updateReferralFocal(Request $request, CaseRecord $case, \App\Models\CaseReferral $referral)
    {
        abort_unless($referral->case_id === $case->id, 404);
        abort_if($referral->isClosed(), 403, 'Referral is closed.');

        $data = $request->validate([
            'focal_person_name'        => 'nullable|string|max:255',
            'focal_person_designation' => 'nullable|string|max:255',
            'focal_person_phone'       => 'nullable|string|max:50',
            'focal_person_email'       => 'nullable|email|max:255',
            'follow_up_date'           => 'nullable|date',
            'partner_tracking_ref'     => 'nullable|string|max:255',
        ]);

        $referral->update($data);

        return redirect()->route('cases.show', $case)
            ->with('success', 'Focal person updated.')
            ->with('activeTab', 'referrals');
    }

    // ── LAS CMS: review ambiguous / unlinked cases ─────────────────────────
    public function lasReview(Request $request)
    {
        $user = $request->user();
        abort_unless($user->isHubCoordinator() || $user->isHead() || $user->isAdmin(), 403);

        $cases = CaseRecord::whereIn('assigned_pathway', ['Court Representation', 'Representation in Court'])
            ->whereNull('external_case_id')
            ->whereNotNull('meta')
            ->whereIn('meta->las_link_status', ['ambiguous', 'name_ambiguous', 'cnic_ambiguous', 'not_matched', 'not_found', 'invalid_cnic', 'cnic_mismatch', 'identity_mismatch', 'name_not_found'])
            ->when(!$user->isHead() && !$user->isAdmin(), fn($q) => $q->where('hub_id', $user->hub_id))
            ->orderByRaw("JSON_EXTRACT(meta, '$.las_link_status') DESC")
            ->orderBy('intake_date')
            ->paginate(20);

        return view('cases.las-review', compact('cases'));
    }

    // ── LAS CMS: select ambiguous candidate ────────────────────────────────
    public function linkLasCandidate(Request $request, CaseRecord $case)
    {
        $user = $request->user();
        abort_unless($user->isHubCoordinator() || $user->isHead(), 403);

        $data = $request->validate([
            'program_id' => 'required|integer|min:1',
        ]);

        Gate::authorize('view', $case);
        abort_unless($case->isCourtRepresentation(), 422, 'LAS CMS is only available for Representation in Court.');
        $linkedId = app(\App\Services\LasCmsSyncService::class)->linkProgram($case, (int) $data['program_id']);
        if (!$linkedId) {
            return back()->withErrors(['program_id' => 'This CMS program could not be verified with the same CNIC and client name.']);
        }
        $case->update(['meta' => array_merge($case->meta ?? [], ['las_link_selected_by' => $user->name])]);

        return redirect()->route('cases.show', $case)
            ->with('success', "Linked to LAS #{$data['program_id']} successfully.");
    }

    // ── Referral: log letter ─────────────────────────────────────────────────
    public function storeReferralLetter(Request $request, CaseRecord $case, \App\Models\CaseReferral $referral)
    {
        abort_unless($referral->case_id === $case->id, 404);
        abort_if($referral->isClosed(), 403, 'Referral is closed.');

        $data = $request->validate([
            'our_ref'     => 'nullable|string|max:255',
            'note'        => 'nullable|string|max:2000',
            'letter_date' => 'required|date',
            'letter_file' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:10240|mimetypes:application/pdf,image/jpeg,image/png,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]);

        $data['case_referral_id'] = $referral->id;
        $data['logged_by']        = auth()->user()->name;

        if ($request->hasFile('letter_file')) {
            $file              = $request->file('letter_file');
            $data['file_path'] = $file->store('referral-letters/' . $case->id, 'local');
            $data['file_name'] = $file->getClientOriginalName();
        }

        unset($data['letter_file']);
        \App\Models\CaseReferralLetter::create($data);

        return redirect()->route('cases.show', $case)
            ->with('success', 'Letter logged.')
            ->with('activeTab', 'referrals');
    }

    // ── Referral: add thread entry ───────────────────────────────────────────
    public function storeReferralThread(Request $request, CaseRecord $case, \App\Models\CaseReferral $referral)
    {
        abort_unless($referral->case_id === $case->id, 404);
        abort_if($referral->isClosed(), 403, 'Referral is closed.');

        $data = $request->validate([
            'direction'            => 'required|in:from_partner,from_us',
            'type'                 => 'required|in:Email,Phone,Meeting,Letter',
            'thread_date'          => 'required|date',
            'note'                 => 'nullable|string|max:4000',
            'follow_up_date'       => 'nullable|date',
            'partner_tracking_ref' => 'nullable|string|max:255',
        ]);

        // Update referral-level fields if provided
        $referralUpdate = array_filter([
            'follow_up_date'       => $data['follow_up_date'] ?? null,
            'partner_tracking_ref' => $data['partner_tracking_ref'] ?? null,
        ]);
        if ($referralUpdate) {
            $referral->update($referralUpdate);
        }

        \App\Models\CaseReferralThread::create([
            'case_referral_id' => $referral->id,
            'direction'        => $data['direction'],
            'type'             => $data['type'],
            'thread_date'      => $data['thread_date'],
            'note'             => $data['note'] ?? null,
            'logged_by'        => auth()->user()->name,
        ]);

        return redirect()->route('cases.show', $case)
            ->with('success', 'Follow-up entry added.')
            ->with('activeTab', 'referrals');
    }

    // ── Referral: close ──────────────────────────────────────────────────────
    public function closeReferral(Request $request, CaseRecord $case, \App\Models\CaseReferral $referral)
    {
        abort_unless($referral->case_id === $case->id, 404);
        abort_if($referral->isClosed(), 403, 'Already closed.');

        $data = $request->validate([
            'closed_outcome' => 'required|string|max:255',
            'closed_note'    => 'nullable|string|max:4000',
            'closed_at'      => 'required|date',
        ]);

        $referral->update([
            'status'         => 'Closed',
            'closed_at'      => $data['closed_at'],
            'closed_outcome' => $data['closed_outcome'],
            'closed_note'    => $data['closed_note'],
        ]);

        return redirect()->route('cases.show', $case)
            ->with('success', 'Referral closed.')
            ->with('activeTab', 'referrals');
    }

    // ── Referral: delete ─────────────────────────────────────────────────────
    public function destroyReferral(Request $request, CaseRecord $case, \App\Models\CaseReferral $referral)
    {
        abort_unless($request->user()->can('cases.edit'), 403);
        abort_unless($referral->case_id === $case->id, 404);

        $referral->delete();

        return redirect()->route('cases.show', $case)
            ->with('success', 'Referral deleted.')
            ->with('activeTab', 'referrals');
    }

    // ── Edit Intake ─────────────────────────────────────────────────────────────
    public function updateIntake(Request $request, CaseRecord $case)
    {
        $user = $request->user();
        abort_unless($user->can('cases.edit') || ($user->isHubCoordinator() && $case->assigned_to === $user->name), 403);

        // Retired values can stay on an existing record, but cannot be newly selected.
        $lookup = fn (string $column, string $group) => $request->input($column) === $case->{$column}
            ? 'exclude'
            : ['sometimes', in_array($column, ['gender', 'primary_issue'], true) ? 'required' : 'nullable', 'string', Lookup::activeRule($group)];
        $data = $request->validate([
            'name'                => 'required|string|max:255',
            'father_husband_name' => 'nullable|string|max:255',
            'gender'              => $lookup('gender', 'intake.gender'),
            'age'                 => 'nullable|integer|min:0|max:120',
            // Leave unchanged legacy identifiers alone when editing unrelated details.
            'cnic'                => $request->input('cnic') === $case->cnic ? 'exclude' : 'nullable|string|digits:13',
            'primary_contact'     => $request->input('primary_contact') === $case->primary_contact ? 'exclude' : 'nullable|string|digits:11',
            'alternative_contact' => $request->input('alternative_contact') === $case->alternative_contact ? 'exclude' : 'nullable|string|digits:11',
            'marital_status'      => $lookup('marital_status', 'intake.marital_status'),
            'religion'            => $lookup('religion', 'intake.religion'),
            'education_level'     => $lookup('education_level', 'intake.education_level'),
            'occupation'          => 'nullable|string|max:100',
            'income_bracket'      => $lookup('income_bracket', 'intake.income_bracket'),
            'disability_status'   => $lookup('disability_status', 'intake.disability_status'),
            'district'            => 'nullable|string|max:100',
            'tehsil'              => 'nullable|string|max:100',
            'union_council'       => 'nullable|string|max:100',
            'language'            => $lookup('language', 'intake.preferred_language'),
            'referral_source'     => $lookup('referral_source', 'intake.referral_source'),
            'primary_issue'       => $lookup('primary_issue', 'case.primary_issue'),
            'secondary_issue'     => 'nullable|string|max:100',
            'urgency'             => $request->input('urgency') === $case->urgency?->value ? 'exclude'
                : ['sometimes', 'required', 'string', Lookup::activeRule('case.urgency'), Rule::enum(\App\Enums\UrgencyLevel::class)],
            'issue_description'   => 'nullable|string|max:5000',
        ]);

        $meta = $case->meta ?? [];
        if (filled($data['cnic'] ?? null)) {
            unset($meta['cnic_unavailable_reason'], $meta['cnic_unavailable_reason_label']);
        }
        if (filled($data['primary_contact'] ?? null)) {
            unset($meta['contact_unavailable_reason'], $meta['contact_unavailable_reason_label']);
        }
        if (array_key_exists('referral_source', $data)) {
            unset($meta['govt_referral_dept'], $meta['ngo_referral_org'], $meta['paralegal_name'], $meta['referral_source_other']);
        }
        if (array_key_exists('language', $data)) {
            unset($meta['language_other']);
        }
        if ($meta !== ($case->meta ?? [])) {
            $data['meta'] = $meta;
        }
        $case->update(array_merge($data, ['last_update' => now()]));

        return redirect()->route('cases.show', $case)
            ->with('activeTab', 'overview')
            ->with('success', 'Intake information updated.');
    }

    // ── Case Messages (Coordinator ↔ Lawyer/Mediator) ─────────────────────────
    public function storeMessage(Request $request, CaseRecord $case)
    {
        $user = $request->user();

        // Only Hub Coordinator, assigned Lawyer/Mediator, or Head may post
        $isCoordinator = $user->isHubCoordinator();
        $isAssigned    = $case->assigned_to && $user->name === $case->assigned_to;
        $isHead        = $user->isHead();

        abort_unless($isCoordinator || $isAssigned || $isHead, 403);

        $request->validate(['body' => 'required|string|max:3000']);

        \App\Models\CaseMessage::create([
            'case_id'   => $case->id,
            'sender_id' => $user->id,
            'body'      => $request->body,
        ]);

        // Notify all other parties who should see this thread
        try {
            $parties = collect();

            // 1. Always notify the assigned person (if set and not the sender)
            if ($case->assigned_to) {
                $assignee = \App\Models\User::where('name', $case->assigned_to)->first();
                if ($assignee) $parties->push($assignee);
            }

            // 2. Always notify Hub Coordinator(s) at this hub
            $coords = \App\Models\User::where('hub_id', $case->hub_id)
                ->where('role', \App\Enums\UserRole::HubCoordinator->value)
                ->get();
            $parties = $parties->merge($coords);

            // 3. Notify Head users globally
            $heads = \App\Models\User::where('role', \App\Enums\UserRole::Head->value)->get();
            $parties = $parties->merge($heads);

            // Exclude the sender, deduplicate
            $recipients = $parties->unique('id')->where('id', '!=', $user->id)->values();

            $preview = mb_strlen($request->body) > 80
                ? mb_substr($request->body, 0, 80) . '…'
                : $request->body;

            foreach ($recipients as $recipient) {
                $recipient->notify(new \App\Notifications\CaseNotification(
                    title:      "New case note — {$case->case_uid}",
                    message:    "{$user->name}: {$preview}",
                    actionText: 'View Case Notes',
                    actionUrl:  route('cases.show', $case) . '#messages',
                    type:       'message',
                ));
            }
        } catch (\Exception $e) {
            \Log::warning("Case note notification failed for {$case->case_uid}: " . $e->getMessage());
        }

        return redirect()->route('cases.show', $case)
            ->with('activeTab', 'messages')
            ->with('success', 'Message sent.');
    }

    public function downloadDocument(\App\Models\Document $document)
    {
        $case = $document->caseRecord()->firstOrFail();
        Gate::authorize('view', $case);

        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $publicDisk = \Illuminate\Support\Facades\Storage::disk('public');

        if ($disk->exists($document->file_path)) {
            return $disk->download($document->file_path, $document->name);
        }
        // Fallback for files uploaded before private-disk migration
        if ($publicDisk->exists($document->file_path)) {
            return $publicDisk->download($document->file_path, $document->name);
        }

        abort(404, 'File not found.');
    }

    public function downloadLetter(\App\Models\CaseReferralLetter $letter)
    {
        $case = $letter->referral()->firstOrFail()->caseRecord()->firstOrFail();
        Gate::authorize('view', $case);

        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $publicDisk = \Illuminate\Support\Facades\Storage::disk('public');

        if ($disk->exists($letter->file_path)) {
            return $disk->download($letter->file_path, $letter->file_name ?? basename($letter->file_path));
        }
        if ($publicDisk->exists($letter->file_path)) {
            return $publicDisk->download($letter->file_path, $letter->file_name ?? basename($letter->file_path));
        }

        abort(404, 'File not found.');
    }

    public function exportExcel(Request $request)
    {
        abort_unless($request->user()->can('reports.export'), 403);

        $filename = 'justice-hub-complete-case-report-' . now()->format('Y-m-d') . '.xlsx';

        return \Maatwebsite\Excel\Facades\Excel::download(
            new \App\Exports\CasesExport($request->all()),
            $filename
        );
    }

    public function destroy(CaseRecord $case)
    {
        abort_unless(auth()->user()->can('cases.delete'), 403, 'You do not have permission to delete cases.');

        $uid = $case->case_uid;

        \Illuminate\Support\Facades\DB::transaction(function () use ($case) {
            $case->serviceEncounters()->delete();
            $case->caseReferrals()->delete();
            $case->documents()->delete();
            $case->feedback()->delete();
            $case->complaints()->delete();
            $case->messages()->delete();
            $case->mediationParties()->delete();
            $case->mediationDiary()->delete();
            $case->caseStudies()->delete();
            $case->transfers()->delete();
            $case->delete();
        });

        return redirect()->route('cases.index')->with('success', "Case {$uid} deleted.");
    }
}
