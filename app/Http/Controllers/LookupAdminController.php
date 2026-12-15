<?php

namespace App\Http\Controllers;

use App\Models\Lookup;
use App\Support\PathwayOptions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LookupAdminController extends Controller
{
    // ─────────────────────────────────────────────────────────────
    // Authorization guard — all methods require lookups.manage
    // ─────────────────────────────────────────────────────────────

    private function guard(Request $request): void
    {
        abort_unless($request->user()->can('lookups.manage'), 403, 'Only the Head (Super Admin) can manage lookup options.');
    }

    // ─────────────────────────────────────────────────────────────
    // Add a new option to an existing group
    // ─────────────────────────────────────────────────────────────

    public function storeOption(Request $request)
    {
        $this->guard($request);

        $request->validate([
            'group_key'    => 'required|string|max:80',
            'value'        => 'required|string|max:100',
            'label'        => 'required|string|max:150',
            'parent_value' => $this->parentRules($request->input('group_key'), 100),
        ]);

        // Specific values like "Other" can be reused under different pathways.
        $exists = $this->optionExists($request->group_key, $request->value, $request->parent_value);

        if ($exists) {
            return back()->withErrors(['value' => 'A "' . $request->value . '" option already exists in this group.'])->withInput();
        }

        // Place at end of current group
        $maxOrder = Lookup::where('group_key', $request->group_key)->max('sort_order') ?? 0;

        Lookup::create([
            'group_key'    => $request->group_key,
            'value'        => $request->value,
            'label'        => $request->label,
            'sort_order'   => $maxOrder + 1,
            'is_active'    => true,
            'parent_value' => $request->parent_value,
            'meta'         => null,
        ]);

        Lookup::clearCache($request->group_key);

        return back()->with('success', "Option \"{$request->label}\" added to {$request->group_key}.");
    }

    // ─────────────────────────────────────────────────────────────
    // Update label and/or sort_order for an existing option
    // ─────────────────────────────────────────────────────────────

    public function updateOption(Request $request, Lookup $lookup)
    {
        $this->guard($request);

        $request->validate([
            'label'        => 'required|string|max:150',
            'sort_order'   => 'required|integer|min:0|max:9999',
            'parent_value' => $this->parentRules($lookup->group_key, 150),
        ]);

        if ($lookup->group_key === 'intake.pathway_specific'
            && $this->optionExists($lookup->group_key, $lookup->value, $request->parent_value, $lookup->id)) {
            return back()->withErrors(['parent_value' => 'This value already exists under the selected pathway.'])->withInput();
        }

        $lookup->update([
            'label'        => $request->label,
            'sort_order'   => $request->sort_order,
            'parent_value' => $request->parent_value,
        ]);

        Lookup::clearCache($lookup->group_key);

        return back()->with('success', "Option \"{$lookup->label}\" updated.");
    }

    // ─────────────────────────────────────────────────────────────
    // Toggle is_active (soft-disable, not delete)
    // ─────────────────────────────────────────────────────────────

    public function toggleOption(Request $request, Lookup $lookup)
    {
        $this->guard($request);

        $lookup->update(['is_active' => !$lookup->is_active]);

        Lookup::clearCache($lookup->group_key);

        $state = $lookup->is_active ? 'activated' : 'deactivated';
        return back()->with('success', "Option \"{$lookup->label}\" {$state}.");
    }

    // ─────────────────────────────────────────────────────────────
    // Hard-delete an option
    // ─────────────────────────────────────────────────────────────

    public function destroyOption(Request $request, Lookup $lookup)
    {
        $this->guard($request);

        $groupKey = $lookup->group_key;
        $label    = $lookup->label ?? $lookup->value;
        $lookup->delete();

        Lookup::clearCache($groupKey);

        return back()->with('success', "Option \"{$label}\" deleted.");
    }

    // ─────────────────────────────────────────────────────────────
    // Create a brand-new group_key with its first option
    // ─────────────────────────────────────────────────────────────

    public function storeGroup(Request $request)
    {
        $this->guard($request);

        $request->validate([
            'group_key'   => [
                'required', 'string', 'max:80',
                'regex:/^[a-z0-9_\-.]+$/',
                // group_key must not already exist
                Rule::unique('lookups', 'group_key'),
            ],
            'first_value' => 'required|string|max:100',
            'first_label' => 'required|string|max:150',
        ]);

        Lookup::create([
            'group_key'  => $request->group_key,
            'value'      => $request->first_value,
            'label'      => $request->first_label,
            'sort_order' => 1,
            'is_active'  => true,
        ]);

        Lookup::clearCache($request->group_key);

        return back()->with('success', "Group \"{$request->group_key}\" created with first option.");
    }

    // ─────────────────────────────────────────────────────────────
    // Bulk reorder: accepts JSON array of [{id, sort_order}]
    // Used by the drag-and-drop up/down buttons
    // ─────────────────────────────────────────────────────────────

    /**
     * Return options for a group as JSON (used by AJAX lookup panel).
     */
    public function groupOptions(Request $request)
    {
        $this->guard($request);

        $groupKey = $request->input('group_key');
        if (! $groupKey) {
            return response()->json(['options' => []]);
        }

        $options = Lookup::where('group_key', $groupKey)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'group_key', 'label', 'value', 'parent_value', 'sort_order', 'is_active']);

        $parents = null;
        if ($groupKey === 'intake.pathway_specific') {
            $parents = collect(Lookup::getOptions('intake.assigned_pathway'))
                ->map(fn ($item) => ['value' => $item['value'], 'label' => $item['label']]);
            $byKey = $parents->keyBy(fn ($item) => PathwayOptions::parentKey($item['value']));
            foreach ($options as $option) {
                if (blank($option->parent_value)) {
                    continue;
                }
                $key = PathwayOptions::parentKey($option->parent_value);
                $option->selected_parent = $byKey[$key]['value'] ?? $option->parent_value;
            }
        }

        return response()->json([
            'group_key'     => $groupKey,
            'parents'       => $parents,
            'active_count'  => $options->where('is_active', true)->count(),
            'inactive_count'=> $options->where('is_active', false)->count(),
            'options'       => $options,
        ]);
    }

    private function parentRules(mixed $group, int $max): array
    {
        $rules = ['nullable', 'string', "max:$max"];
        if ($group === 'intake.pathway_specific') {
            $rules[] = Rule::in(array_column(Lookup::getOptions('intake.assigned_pathway'), 'value'));
        }

        return $rules;
    }

    private function optionExists(string $group, string $value, ?string $parent, ?int $except = null): bool
    {
        $matches = Lookup::where('group_key', $group)->where('value', $value);
        if ($group !== 'intake.pathway_specific') {
            return $matches->exists();
        }

        if ($except !== null) {
            $matches->whereKeyNot($except);
        }

        return $matches->get(['parent_value'])->contains(fn ($row) => blank($parent)
            || blank($row->parent_value)
            || PathwayOptions::parentKey($row->parent_value) === PathwayOptions::parentKey($parent));
    }

    public function reorderGroup(Request $request)
    {
        $this->guard($request);

        $request->validate([
            'group_key' => 'required|string|max:80',
            'order'     => 'required|array|min:1',
            'order.*.id'         => 'required|integer|exists:lookups,id',
            'order.*.sort_order' => 'required|integer|min:0|max:9999',
        ]);

        foreach ($request->order as $item) {
            Lookup::where('id', $item['id'])->update(['sort_order' => $item['sort_order']]);
        }

        Lookup::clearCache($request->group_key);

        return response()->json(['ok' => true]);
    }
}
