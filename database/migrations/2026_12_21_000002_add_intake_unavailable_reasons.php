<?php

use App\Models\Lookup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $group = 'intake.unavailable_reason';
        DB::transaction(function () use ($group) {
            $existing = DB::table('lookups')->where('group_key', $group)->get(['value', 'sort_order']);
            $order = (int) $existing->max('sort_order');
            $now = now();
            foreach ([
                '999' => "Don't know",
                '998' => 'Refused to answer',
                '997' => 'Not applicable',
                '888' => 'Data not available',
            ] as $code => $label) {
                if ($existing->contains('value', (string) $code)) {
                    continue;
                }
                DB::table('lookups')->insert([
                    'group_key' => $group, 'value' => (string) $code, 'label' => $label,
                    'sort_order' => ++$order, 'is_active' => true,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
        Lookup::clearCache($group);
    }

    public function down(): void
    {
        // These are editable Settings records. Keep them and existing case history on rollback.
    }
};
