<?php

namespace App\Support;

use App\Models\Lookup;
use App\Models\Partner;
use Illuminate\Support\Str;

class PathwayOptions
{
    private const ADR = 'ADR / Dispute Resolution Support';
    private const GOVERNMENT = 'Government Department / Public Institution';
    private const NGO = 'Civil Society / NGO / CSO / NPO';

    public static function parentKey(string $value): string
    {
        $key = Str::lower(Str::squish(str_replace('/', ' / ', $value)));

        // Older Settings entries used free text for the parent.
        return match ($key) {
            'legal advise / consultation' => 'legal advice / consultation',
            'representation in court' => 'court representation',
            default => $key,
        };
    }

    /** @return array<string, list<array{value: string, label: string}>> */
    public static function byPathway(bool $forTransfer = false): array
    {
        $rows = Lookup::where('group_key', 'intake.pathway_specific')
            ->orderBy('sort_order')->orderBy('id')
            ->get(['parent_value', 'value', 'label', 'is_active']);

        $categories = ['ADR', 'Mediation', 'Legal Aid', 'Government'];
        if ($forTransfer) {
            $categories[] = 'NGO';
        }
        $partners = Partner::whereIn('category', $categories)
            ->orderBy('name')->get(['name', 'category']);

        $extras = [
            self::ADR => $partners->whereIn('category', ['ADR', 'Mediation', 'Legal Aid'])->pluck('name'),
            self::GOVERNMENT => $partners->where('category', 'Government')->pluck('name'),
        ];
        // Intake has a separate organisation field. Transfers use the specific dropdown.
        if ($forTransfer) {
            $extras[self::NGO] = $partners->where('category', 'NGO')->pluck('name');
        }

        // A blank parent means the option is shared by every primary pathway.
        $parentKeys = $rows->map(fn ($row) => filled($row->parent_value) ? self::parentKey($row->parent_value) : null);
        $result = [];
        foreach (Lookup::getOptions('intake.assigned_pathway') as $primary) {
            $parent = $primary['value'];
            $key = self::parentKey($parent);
            $options = [];
            $configured = [];
            foreach ($rows as $index => $row) {
                if ($parentKeys[$index] !== null && $parentKeys[$index] !== $key) {
                    continue;
                }
                $configured[$row->value] = true;
                if ($row->is_active) {
                    $options[$row->value] = [
                        'value' => $row->value,
                        'label' => filled($row->label) ? $row->label : $row->value,
                    ];
                }
            }

            // A deactivated lookup must stay hidden even if a partner has the same name.
            if (isset($extras[$parent])) {
                foreach ($extras[$parent]->push('Other') as $name) {
                    if (! isset($configured[$name])) {
                        $options[$name] = ['value' => $name, 'label' => $name];
                    }
                }
            }
            $result[$parent] = array_values($options);
        }

        return $result;
    }
}
