<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // Copy this installation's real partner options once. Settings owns subsequent edits.
            $sources = [
                'Government Department / Public Institution' => ['Government'],
                'ADR / Dispute Resolution Support' => ['ADR', 'Mediation', 'Legal Aid'],
                'Civil Society / NGO / CSO / NPO' => ['NGO', 'Civil Society', 'CSO', 'NPO'],
            ];
            $group = 'intake.pathway_specific';
            $existing = DB::table('lookups')->where('group_key', $group)->get();
            $order = (int) $existing->max('sort_order');
            $key = static fn ($name) => Str::lower(Str::squish(str_replace('/', ' / ', $name)));
            $now = now();
            $insert = [];

            // Keep existing request values and the boolean consent field compatible.
            foreach (['Yes, I consent', "No, I don't"] as $index => $value) {
                if (!DB::table('lookups')->where('group_key', 'intake.consent')->where('value', $value)->exists()) {
                    $insert[] = [
                        'group_key' => 'intake.consent', 'parent_value' => null,
                        'value' => $value, 'label' => $value, 'sort_order' => $index,
                        'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
                    ];
                }
            }

            foreach ($sources as $parent => $categories) {
                // Preserve shared values, custom labels, sorting and disabled options.
                $seen = [];
                foreach ($existing as $row) {
                    if (blank($row->parent_value) || $key($row->parent_value) === $key($parent)) {
                        $seen[$key($row->value)] = true;
                    }
                }
                $names = DB::table('partners')->whereIn('category', $categories)->orderBy('name')->pluck('name');
                // The previous form appended Other after the partner names for these three lists.
                $names->push('Other');

                foreach ($names as $name) {
                    $value = trim($name);
                    $normalized = $key($value);
                    if ($normalized === '' || isset($seen[$normalized])) {
                        continue;
                    }
                    $seen[$normalized] = true;
                    $insert[] = [
                        'group_key' => $group,
                        'parent_value' => $parent,
                        'value' => $value,
                        'label' => $value,
                        'sort_order' => ++$order,
                        'is_active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            foreach (array_chunk($insert, 100) as $batch) {
                DB::table('lookups')->insert($batch);
            }
        });

        \App\Models\Lookup::clearCache('intake.consent');
        \App\Models\Lookup::clearCache('intake.pathway_specific');
    }

    public function down(): void
    {
        // Imported rows become editable Settings data. A code rollback must preserve them.
    }
};
