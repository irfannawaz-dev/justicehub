<?php

namespace App\Support;

use App\Models\Lookup;
use Illuminate\Support\Str;

class PathwayOptions
{
    public const GOVERNMENT = 'Government Department / Public Institution';
    public const NGO = 'Civil Society / NGO / CSO / NPO';

    public static function parentKey(string $value): string
    {
        $key = Str::lower(Str::squish(str_replace('/', ' / ', $value)));

        // Older Settings entries used free text for the parent.
        return match ($key) {
            'legal advise / consultation' => 'legal advice / consultation',
            'representation in court' => 'court representation',
            'provincial ombudsman / mohtasib' => 'provincial ombudsman',
            'federal ombudsman / mohtasib' => 'federal ombudsman',
            default => $key,
        };
    }

    // Keep the named forTransfer argument used by the existing case view.
    /** @return array<string, list<array{value: string, label: string}>> */
    public static function byPathway(bool $forTransfer = false): array
    {
        $rows = Lookup::where('group_key', 'intake.pathway_specific')
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['parent_value', 'value', 'label']);

        // A blank parent means the option is shared by every primary pathway.
        $parentKeys = $rows->map(fn ($row) => filled($row->parent_value) ? self::parentKey($row->parent_value) : null);
        $result = [];
        foreach (Lookup::getOptions('intake.assigned_pathway') as $primary) {
            $key = self::parentKey($primary['value']);
            $options = [];
            foreach ($rows as $index => $row) {
                if ($parentKeys[$index] !== null && $parentKeys[$index] !== $key) {
                    continue;
                }
                $options[$row->value] = [
                    'value' => $row->value,
                    'label' => filled($row->label) ? $row->label : $row->value,
                ];
            }
            $result[$primary['value']] = array_values($options);
        }

        return $result;
    }

    public static function complaintDepartments(): array
    {
        $departments = [];
        foreach (Lookup::where('group_key', 'intake.complaint_department')->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get() as $row) {
            // Group aliases before inserting so edits to sort order apply to both lists.
            $parent = match (self::parentKey($row->parent_value ?? '')) {
                'provincial ombudsman' => 'Provincial Ombudsman',
                'federal ombudsman' => 'Federal Ombudsman',
                default => $row->parent_value ?: '__all__',
            };
            $departments[$parent][$row->value] = $row->label ?: $row->value;
        }
        // ADR and Government use different labels for the same two offices.
        foreach (['Provincial Ombudsman', 'Federal Ombudsman'] as $office) {
            $departments[$office.' / Mohtasib'] = $departments[$office] ?? [];
        }
        return $departments;
    }

    public static function departmentsFor(string $specific): array
    {
        if (!preg_match('/ombudsman|mohtasib/i', $specific)) {
            return [];
        }
        $departments = self::complaintDepartments();

        return ($departments[$specific] ?? []) + ($departments['__all__'] ?? []);
    }
}
