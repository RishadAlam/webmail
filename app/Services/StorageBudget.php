<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class StorageBudget
{
    public function measuredBytes(): ?int
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => (int) DB::scalar('select pg_database_size(current_database())'),
            // InnoDB table statistics; they can lag recent writes by a few seconds.
            'mysql', 'mariadb' => (int) DB::scalar('select coalesce(sum(data_length + index_length), 0) from information_schema.tables where table_schema = database()'),
            default => null,
        };
    }

    public function permits(int $logicalGrowth): bool
    {
        $measured = $this->measuredBytes();
        if ($measured === null) {
            return app()->environment(['local', 'testing']);
        }

        // Logical content is not physical storage. Allow room for encryption,
        // retained payload copies, indexes and transaction/page overhead.
        return $measured + max(65536, $logicalGrowth * 6) < config('webmail.database_stop_bytes');
    }
}
