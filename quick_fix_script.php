<?php
/**
 * Xboard StatUserJob 快速修复脚本
 * 使用方法: php quick_fix_script.php
 */

require_once 'vendor/autoload.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StatUserJobQuickFix
{
    public function __construct()
    {
        echo "=== Xboard StatUserJob 快速修复工具 ===\n\n";
    }

    /**
     * 执行完整修复流程
     */
    public function run()
    {
        try {
            $this->step1_backup();
            $this->step2_analyzeProblems();
            $this->step3_cleanupDuplicates();
            $this->step4_verifyFix();
            
            echo "\n✅ 修复完成！请按照指南修改 StatUserJob.php 文件\n";
            
        } catch (Exception $e) {
            echo "\n❌ 修复失败: " . $e->getMessage() . "\n";
            echo "请手动执行修复步骤\n";
        }
    }

    /**
     * 步骤1: 备份数据
     */
    private function step1_backup()
    {
        echo "📦 步骤1: 备份数据表...\n";
        
        $backupTable = 'v2_stat_user_backup_' . date('YmdHis');
        
        DB::statement("CREATE TABLE {$backupTable} AS SELECT * FROM v2_stat_user");
        
        $count = DB::table($backupTable)->count();
        echo "   ✓ 已备份 {$count} 条记录到表 {$backupTable}\n\n";
    }

    /**
     * 步骤2: 分析问题
     */
    private function step2_analyzeProblems()
    {
        echo "🔍 步骤2: 分析重复数据...\n";
        
        $duplicates = DB::select("
            SELECT user_id, server_rate, record_at, record_type, COUNT(*) as count
            FROM v2_stat_user 
            GROUP BY user_id, server_rate, record_at, record_type 
            HAVING COUNT(*) > 1
            ORDER BY count DESC
            LIMIT 10
        ");

        if (empty($duplicates)) {
            echo "   ✓ 未发现重复数据\n\n";
            return;
        }

        echo "   ⚠️  发现 " . count($duplicates) . " 组重复数据:\n";
        foreach ($duplicates as $dup) {
            echo "     - 用户 {$dup->user_id}, server_rate {$dup->server_rate}, record_at {$dup->record_at}: {$dup->count} 条记录\n";
        }
        echo "\n";
    }

    /**
     * 步骤3: 清理重复数据
     */
    private function step3_cleanupDuplicates()
    {
        echo "🧹 步骤3: 清理重复数据...\n";
        
        // 获取所有重复记录组
        $duplicateGroups = DB::select("
            SELECT user_id, server_rate, record_at, record_type
            FROM v2_stat_user 
            GROUP BY user_id, server_rate, record_at, record_type 
            HAVING COUNT(*) > 1
        ");

        $mergedCount = 0;
        $deletedCount = 0;

        foreach ($duplicateGroups as $group) {
            // 获取这组重复记录
            $records = DB::table('v2_stat_user')
                ->where('user_id', $group->user_id)
                ->where('server_rate', $group->server_rate)
                ->where('record_at', $group->record_at)
                ->where('record_type', $group->record_type)
                ->orderBy('id')
                ->get();

            if ($records->count() > 1) {
                // 计算合并后的值
                $totalU = $records->sum('u');
                $totalD = $records->sum('d');
                $minCreatedAt = $records->min('created_at');
                $maxUpdatedAt = $records->max('updated_at');

                // 更新第一条记录
                $keepRecord = $records->first();
                DB::table('v2_stat_user')
                    ->where('id', $keepRecord->id)
                    ->update([
                        'u' => $totalU,
                        'd' => $totalD,
                        'created_at' => $minCreatedAt,
                        'updated_at' => $maxUpdatedAt
                    ]);

                // 删除其他记录
                $deleteIds = $records->skip(1)->pluck('id')->toArray();
                $deleted = DB::table('v2_stat_user')->whereIn('id', $deleteIds)->delete();
                
                $deletedCount += $deleted;
                $mergedCount++;
                
                echo "   ✓ 合并用户 {$group->user_id} 的 {$records->count()} 条重复记录\n";
            }
        }

        echo "   📊 总计: 合并了 {$mergedCount} 组记录, 删除了 {$deletedCount} 条重复记录\n\n";
    }

    /**
     * 步骤4: 验证修复结果
     */
    private function step4_verifyFix()
    {
        echo "✅ 步骤4: 验证修复结果...\n";
        
        $remaining = DB::select("
            SELECT COUNT(*) as count
            FROM (
                SELECT user_id, server_rate, record_at, record_type, COUNT(*) as cnt
                FROM v2_stat_user 
                GROUP BY user_id, server_rate, record_at, record_type 
                HAVING COUNT(*) > 1
            ) as duplicates
        ");

        $duplicateCount = $remaining[0]->count ?? 0;
        
        if ($duplicateCount == 0) {
            echo "   ✓ 所有重复数据已清理完成\n";
        } else {
            echo "   ⚠️  仍有 {$duplicateCount} 组重复数据需要处理\n";
        }

        $totalRecords = DB::table('v2_stat_user')->count();
        echo "   📊 当前表中共有 {$totalRecords} 条记录\n\n";
    }

    /**
     * 生成修复后的 StatUserJob 代码
     */
    public function generateFixedCode()
    {
        $code = '<?php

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

    public function handle()
    {
        try {
            // 使用 INSERT ... ON DUPLICATE KEY UPDATE 避免重复插入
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
}';

        file_put_contents('StatUserJob_Fixed.php', $code);
        echo "📝 已生成修复后的代码文件: StatUserJob_Fixed.php\n";
        echo "请将此文件内容复制到 app/Jobs/StatUserJob.php\n\n";
    }
}

// 执行修复
if (php_sapi_name() === 'cli') {
    $fixer = new StatUserJobQuickFix();
    
    echo "请选择操作:\n";
    echo "1. 执行完整修复流程\n";
    echo "2. 仅生成修复代码\n";
    echo "3. 仅分析问题\n";
    echo "请输入选项 (1-3): ";
    
    $choice = trim(fgets(STDIN));
    
    switch ($choice) {
        case '1':
            $fixer->run();
            $fixer->generateFixedCode();
            break;
        case '2':
            $fixer->generateFixedCode();
            break;
        case '3':
            $fixer->step2_analyzeProblems();
            break;
        default:
            echo "无效选项\n";
    }
}
?>