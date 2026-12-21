<?php

use App\Models\ConfigSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Earlier releases copied the previous plaintext value of an encrypted setting
 * into audit_logs.before. This masks those values and keeps the rows.
 *
 * down() does nothing: the point is that the values cannot come back.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('audit_logs')
            ->where('auditable_type', ConfigSetting::class)
            ->whereNotNull('before')
            ->whereIn('auditable_id', DB::table('config_settings')
                ->where(fn ($q) => $q->where('is_encrypted', true)->orWhere('type', 'secret'))
                ->select('id'))
            ->orderBy('id')
            ->each(function (object $row) {
                $before = json_decode($row->before, true);

                if (is_array($before) && isset($before['value'])) {
                    $before['value'] = '***';
                    DB::table('audit_logs')->where('id', $row->id)->update(['before' => json_encode($before)]);
                }
            });
    }

    public function down(): void {}
};
