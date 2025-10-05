<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $userId;
    protected $serverRate;
    protected $recordAt;
    protected $recordType;
    protected $u;
    protected $d;

    public function __construct($userId, $serverRate, $recordAt, $recordType, $u = 0, $d = 0)
    {
        $this->userId = $userId;
        $this->serverRate = $serverRate;
        $this->recordAt = $recordAt;
        $this->recordType = $recordType;
        $this->u = $u;
        $this->d = $d;
    }

    /**
     * 方法1: 使用 INSERT ... ON DUPLICATE KEY UPDATE (推荐)
     */
    public function handle()
    {
        try {
            // 方法1: 使用原生SQL的 ON DUPLICATE KEY UPDATE
            DB::statement("
                INSERT INTO v2_stat_user 
                (user_id, server_rate, record_at, record_type, u, d, updated_at, created_at) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE 
                    u = u + VALUES(u),
                    d = d + VALUES(d),
                    updated_at = VALUES(updated_at)
            ", [
                $this->userId,
                $this->serverRate,
                $this->recordAt,
                $this->recordType,
                $this->u,
                $this->d,
                time(),
                time()
            ]);

            Log::info("StatUserJob completed successfully for user {$this->userId}");

        } catch (\Exception $e) {
            Log::error("StatUserJob failed for user {$this->userId}: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * 方法2: 使用 updateOrInsert (Laravel Eloquent方式)
     */
    public function handleWithUpdateOrInsert()
    {
        try {
            DB::table('v2_stat_user')->updateOrInsert(
                [
                    'user_id' => $this->userId,
                    'server_rate' => $this->serverRate,
                    'record_at' => $this->recordAt,
                    'record_type' => $this->recordType
                ],
                [
                    'u' => DB::raw('u + ' . $this->u),
                    'd' => DB::raw('d + ' . $this->d),
                    'updated_at' => time(),
                    'created_at' => time()
                ]
            );

            Log::info("StatUserJob completed successfully for user {$this->userId}");

        } catch (\Exception $e) {
            Log::error("StatUserJob failed for user {$this->userId}: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * 方法3: 先检查再插入 (性能较低，但逻辑清晰)
     */
    public function handleWithCheck()
    {
        try {
            $existing = DB::table('v2_stat_user')
                ->where('user_id', $this->userId)
                ->where('server_rate', $this->serverRate)
                ->where('record_at', $this->recordAt)
                ->where('record_type', $this->recordType)
                ->first();

            if ($existing) {
                // 更新现有记录
                DB::table('v2_stat_user')
                    ->where('id', $existing->id)
                    ->update([
                        'u' => $existing->u + $this->u,
                        'd' => $existing->d + $this->d,
                        'updated_at' => time()
                    ]);
            } else {
                // 插入新记录
                DB::table('v2_stat_user')->insert([
                    'user_id' => $this->userId,
                    'server_rate' => $this->serverRate,
                    'record_at' => $this->recordAt,
                    'record_type' => $this->recordType,
                    'u' => $this->u,
                    'd' => $this->d,
                    'updated_at' => time(),
                    'created_at' => time()
                ]);
            }

            Log::info("StatUserJob completed successfully for user {$this->userId}");

        } catch (\Exception $e) {
            Log::error("StatUserJob failed for user {$this->userId}: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * 方法4: 使用事务确保数据一致性
     */
    public function handleWithTransaction()
    {
        try {
            DB::beginTransaction();

            $existing = DB::table('v2_stat_user')
                ->where('user_id', $this->userId)
                ->where('server_rate', $this->serverRate)
                ->where('record_at', $this->recordAt)
                ->where('record_type', $this->recordType)
                ->lockForUpdate()  // 行锁防止并发问题
                ->first();

            if ($existing) {
                DB::table('v2_stat_user')
                    ->where('id', $existing->id)
                    ->update([
                        'u' => $existing->u + $this->u,
                        'd' => $existing->d + $this->d,
                        'updated_at' => time()
                    ]);
            } else {
                DB::table('v2_stat_user')->insert([
                    'user_id' => $this->userId,
                    'server_rate' => $this->serverRate,
                    'record_at' => $this->recordAt,
                    'record_type' => $this->recordType,
                    'u' => $this->u,
                    'd' => $this->d,
                    'updated_at' => time(),
                    'created_at' => time()
                ]);
            }

            DB::commit();
            Log::info("StatUserJob completed successfully for user {$this->userId}");

        } catch (\Exception $e) {
            DB::rollback();
            Log::error("StatUserJob failed for user {$this->userId}: " . $e->getMessage());
            throw $e;
        }
    }
}