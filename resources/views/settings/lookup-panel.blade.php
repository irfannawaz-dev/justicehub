@php
    [$step, $translation] = \App\Models\Lookup::INTAKE_FIELDS[$groupKey] ?? [null, null];
    $consent = $groupKey === 'intake.consent';
    $active = $options->where('is_active', true)->count();
    $hasParent = $parents !== null || !$step;
    $parentHeading = $groupKey === 'intake.complaint_department' ? 'Ombudsman' : ($parents !== null ? 'Primary pathway' : 'Parent');
    $parentLabels = $parents?->pluck('label', 'value');
    // Reuse the same four icons for every row in the group.
    $editIcon = svg('lucide-pencil');
    $disableIcon = svg('lucide-ban');
    $enableIcon = svg('lucide-check-circle-2');
    $deleteIcon = svg('lucide-trash-2');
@endphp
<section class="lookup-header">
    <div class="lookup-title">
        <div>
            @if($translation)<strong>Step {{ $step }} · {{ __($translation) }}</strong>@endif
            <div class="mono" dir="ltr">{{ $groupKey }}</div>
        </div>
        <span>{{ $active }} active · {{ $options->count() - $active }} inactive</span>
    </div>
    @switch($groupKey)
        @case('intake.pathway_govt')
            <p>This older list does not control New Intake. For Government partners, open <a href="{{ route('settings.index', ['lookup_group' => 'intake.pathway_specific']) }}#jh-lookup-manager">Step 5 · Specific pathway</a>.</p>
            @break
        @case('intake.district')
            <p>For New Intake addresses, use <a href="#jh-locations">Location Management</a>.</p>
            @break
        @case('intake.staff')
        @case('intake.staff_designation')
        @case('intake.hub_location')
            <p>New Intake reads active hubs, staff and user records directly. Changes to this list do not change assignments.</p>
            @break
        @case('intake.unavailable_reason')
            <p>These reasons appear when the CNIC or primary contact number is unavailable. Both fields use the same list.</p>
            @break
        @case('intake.consent')
            <p>You can edit the wording and order. Keep the meaning of each consent choice unchanged.</p>
            @break
        @case('intake.pathway_specific')
            <p>Select a primary pathway to see its options. Shared options appear in every pathway.</p>
            @break
        @case('intake.complaint_department')
            <p>ADR and Government use the same list for each Ombudsman.</p>
            @break
    @endswitch
    @unless($consent)
        <details>
            <summary>+ Add option</summary>
            <form method="POST" action="{{ route('lookups.option.store') }}" class="lookup-form" id="lookup-add">
                @csrf
                <input type="hidden" name="group_key" value="{{ $groupKey }}">
                <label>Display label <input name="label" class="inp" required maxlength="150"></label>
                <label>Stored value
                    @if($groupKey === 'case.urgency')
                        <select name="value" class="inp" required>
                            <option value="">Select urgency</option>
                            @foreach(\App\Enums\UrgencyLevel::cases() as $urgency)
                                <option @disabled($options->contains('value', $urgency->value))>{{ $urgency->value }}</option>
                            @endforeach
                        </select>
                    @else
                        <input name="value" class="inp" required maxlength="100">
                    @endif
                </label>
                @if($hasParent)
                    <label class="lookup-parent">{{ $parentHeading }}
                        @include('settings.lookup-parent')
                    </label>
                @endif
                <button type="submit" class="btn-primary">Add</button>
            </form>
        </details>
    @endunless
</section>
<div class="lookup-tools">
    @if($parents !== null)
        <select id="lookup-parent-filter" class="inp" aria-label="Filter by {{ $parentHeading }}">
            <option value="">All {{ $parentHeading === 'Ombudsman' ? 'Ombudsmen' : 'primary pathways' }}</option>
            @foreach($parents as $parent)
                <option value="{{ $parent['value'] }}">{{ $parent['label'] }}</option>
            @endforeach
        </select>
    @endif
    <input type="search" id="lookup-option-search" class="inp" placeholder="Search options" aria-label="Search options">
    <span id="lookup-option-count" aria-live="polite"></span>
</div>
<div class="lookup-list jh-scroll">
    <table>
        <thead>
            <tr><th>Order</th><th>Label and stored value</th>@if($hasParent)<th>{{ $parentHeading }}</th>@endif<th>Status</th><th>Actions</th></tr>
        </thead>
        <tbody>
            @foreach($options as $option)
                @php
                    $label = filled($option->label) ? $option->label : $option->value;
                    $selected = $option->selected_parent ?? $option->parent_value;
                    $protected = $consent && in_array($option->value, [\App\Models\Lookup::CONSENT_YES, \App\Models\Lookup::CONSENT_NO], true);
                @endphp
                <tr id="lookup-option-{{ $option->id }}" data-option="{{ $option->id }}" data-parent="{{ $selected }}"
                    data-label="{{ $label }}" data-value="{{ $option->value }}" data-order="{{ $option->sort_order }}"
                    data-action="{{ route('lookups.option.update', $option) }}" data-active="{{ (int)$option->is_active }}">
                    <td class="mono">{{ $option->sort_order }}</td>
                    <td><strong>{{ $label }}</strong>
                        @if($label !== $option->value)<small class="mono" dir="auto">{{ $option->value }}</small>@endif
                    </td>
                    @if($hasParent)
                        <td class="lookup-parent-name">{{ $parentLabels?->get($selected) ?? ($selected ?: ($parents ? 'Shared' : '—')) }}</td>
                    @endif
                    <td><span class="lookup-status">{{ $option->is_active ? 'Active' : 'Inactive' }}</span></td>
                    <td>
                        <div class="lookup-actions">
                            <button title="Edit" type="button" data-edit aria-label="Edit {{ $label }}">{{ $editIcon }}</button>
                            @if(!$protected || !$option->is_active)
                                <form method="POST" action="{{ route('lookups.option.toggle', $option) }}">
                                    @csrf
                                    <button type="submit" title="{{ $option->is_active ? 'Deactivate' : 'Activate' }}" aria-label="{{ $option->is_active ? 'Deactivate' : 'Activate' }} {{ $label }}">
                                        {{ $option->is_active ? $disableIcon : $enableIcon }}
                                    </button>
                                </form>
                            @endif
                            @unless($protected)
                                <form method="POST" action="{{ route('lookups.option.destroy', $option) }}" data-delete>
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" title="Delete" aria-label="Delete {{ $label }}">{{ $deleteIcon }}</button>
                                </form>
                            @endunless
                        </div>
                    </td>
                </tr>
            @endforeach
            <tr id="lookup-edit" hidden>
                <td colspan="{{ $hasParent ? 5 : 4 }}">
                    <form method="POST" class="lookup-form">
                        @csrf
                        @method('PATCH')
                        <label>Display label <input name="label" class="inp" required maxlength="150"></label>
                        <label>Order <input type="number" class="inp" name="sort_order" required min="0" max="9999"></label>
                        <div class="lookup-original">Stored value <span class="mono" dir="auto"></span></div>
                        @if($hasParent)
                            <label class="lookup-parent">{{ $parentHeading }}
                                @include('settings.lookup-parent')
                            </label>
                        @endif
                        <div class="lookup-actions">
                            <button class="btn-primary" type="submit">Save</button>
                            <button type="button" class="btn-ghost" data-cancel>Cancel</button>
                        </div>
                    </form>
                </td>
            </tr>
        </tbody>
    </table>
    <div class="lookup-empty" hidden>No matching options</div>
</div>
