<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

class FixV2StatUserDuplicate extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        // 方案1: 清理重复数据并重建唯一索引
        $this->cleanupDuplicateRecords();
        
        // 方案2: 如果需要修改索引结构
        // $this->modifyUniqueIndex();
    }

    /**
     * 清理重复记录
     */
    private function cleanupDuplicateRecords()
    {
        // 1. 找出所有重复的记录组合
        $duplicates = DB::select("
            SELECT user_id, server_rate, record_at, record_type, COUNT(*) as count
            FROM v2_stat_user 
            GROUP BY user_id, server_rate, record_at, record_type 
            HAVING COUNT(*) > 1
        ");

        foreach ($duplicates as $duplicate) {
            // 2. 对于每组重复记录，保留最新的一条，合并数据
            $records = DB::table('v2_stat_user')
                ->where('user_id', $duplicate->user_id)
                ->where('server_rate', $duplicate->server_rate)
                ->where('record_at', $duplicate->record_at)
                ->where('record_type', $duplicate->record_type)
                ->orderBy('id')
                ->get();

            if ($records->count() > 1) {
                // 计算总的 u 和 d 值
                $totalU = $records->sum('u');
                $totalD = $records->sum('d');
                
                // 保留第一条记录，更新其值
                $keepRecord = $records->first();
                DB::table('v2_stat_user')
                    ->where('id', $keepRecord->id)
                    ->update([
                        'u' => $totalU,
                        'd' => $totalD,
                        'updated_at' => time()
                    ]);

                // 删除其他重复记录
                $deleteIds = $records->skip(1)->pluck('id')->toArray();
                DB::table('v2_stat_user')->whereIn('id', $deleteIds)->delete();

                echo "Merged duplicate records for user {$duplicate->user_id}, server_rate {$duplicate->server_rate}, record_at {$duplicate->record_at}\n";
            }
        }
    }

    /**
     * 修改唯一索引（如果需要）
     */
    private function modifyUniqueIndex()
    {
        Schema::table('v2_stat_user', function (Blueprint $table) {
            // 如果需要删除现有索引并重建
            // $table->dropUnique('server_rate_user_id_record_at');
            
            // 重新创建唯一索引
            // $table->unique(['server_rate', 'user_id', 'record_at', 'record_type'], 'server_rate_user_id_record_at_type');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        // 回滚操作（如果需要）
    }
}