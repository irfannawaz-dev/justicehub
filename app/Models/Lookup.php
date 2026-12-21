<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

class Lookup extends Model
{
    public const CONSENT_YES = 'Yes, I consent';
    public const CONSENT_NO = "No, I don't";

    // Keep the form's groups available in Settings even when they have no rows.
    public const INTAKE_FIELDS = [
        'intake.consent' => [1, 'intake.consent'],
        'intake.referral_source' => [2, 'intake.heard_about'],
        'intake.ngo_referral' => [2, 'intake.ngo_referral'],
        'intake.govt_referral' => [2, 'intake.govt_referral'],
        'intake.unavailable_reason' => [3, 'intake.unavailable_reasons'],
        'intake.gender' => [3, 'intake.gender'],
        'intake.marital_status' => [3, 'intake.marital_status'],
        'intake.religion' => [3, 'intake.religion'],
        'intake.education_level' => [3, 'intake.education_level'],
        'intake.income_bracket' => [3, 'intake.monthly_income'],
        'intake.disability_status' => [3, 'intake.disability'],
        'intake.preferred_language' => [3, 'intake.preferred_lang'],
        'case.primary_issue' => [4, 'intake.category'],
        'case.urgency' => [4, 'intake.urgency'],
        'intake.assigned_pathway' => [5, 'intake.primary_pathway'],
        'intake.pathway_specific' => [5, 'intake.specific_pathway'],
        'intake.complaint_department' => [5, 'intake.complaint_dept'],
    ];

    protected $fillable = [
        'group_key', 'value', 'label', 'sort_order',
        'is_active', 'parent_value', 'meta',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'meta' => 'array',
        ];
    }

    /**
     * Get active options for a group key (cached).
     */
    public static function getOptions(string $groupKey, ?string $parentValue = null): array
    {
        // Keep a single cache entry per group so changing a parent invalidates both lists.
        $cacheKey = "lookups.v2.{$groupKey}";
        $ttl = config('justice_hub.dashboard.lookups_cache_ttl', 86400);

        $rows = Cache::remember($cacheKey, $ttl, function () use ($groupKey) {
            return static::where('group_key', $groupKey)
                ->where('is_active', true)
                ->orderBy('sort_order')->orderBy('id')
                ->get(['value', 'label', 'meta', 'parent_value'])->toArray();
        });

        return collect($rows)
            ->filter(fn ($row) => $parentValue === null || $row['parent_value'] === $parentValue)
            ->filter(fn ($row) => match ($groupKey) {
                'intake.consent' => in_array($row['value'], [self::CONSENT_YES, self::CONSENT_NO], true),
                'case.urgency' => \App\Enums\UrgencyLevel::tryFrom($row['value']) !== null,
                default => true,
            })
            ->map(fn ($row) => [
                'value' => $row['value'],
                'label' => filled($row['label']) ? $row['label'] : $row['value'],
                'meta'  => $row['meta'],
            ])->values()->all();
    }

    /**
     * Get a simple value => label map for use in Blade selects.
     */
    public static function selectOptions(string $groupKey, ?string $parentValue = null): array
    {
        return collect(static::getOptions($groupKey, $parentValue))
            ->pluck('label', 'value')
            ->toArray();
    }

    public static function activeRule(string $groupKey): \Illuminate\Validation\Rules\In
    {
        return Rule::in(array_column(self::getOptions($groupKey), 'value'));
    }

    /**
     * Clear all lookup caches.
     */
    public static function clearCache(?string $groupKey = null): void
    {
        if ($groupKey) {
            Cache::forget("lookups.v2.{$groupKey}");
        } else {
            // Clear all lookup keys
            $groups = static::select('group_key')->distinct()->pluck('group_key');
            foreach ($groups as $group) {
                Cache::forget("lookups.v2.{$group}");
            }
        }
    }
}
