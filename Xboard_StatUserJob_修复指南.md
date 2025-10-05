# Xboard StatUserJob 重复记录错误修复指南

## 问题分析

### 错误信息
```
SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '0.00-86-1759593600' for key 'server_rate_user_id_record_at'
```

### 问题原因
1. **唯一索引冲突**: `v2_stat_user` 表有唯一索引 `server_rate_user_id_record_at`
2. **并发插入**: 多个 StatUserJob 同时运行，尝试插入相同的记录组合
3. **重复执行**: Job 可能因为其他原因失败后重试，导致重复插入

### 影响范围
- 用户统计数据可能丢失
- Job 队列可能堵塞
- 系统日志充满错误信息

## 修复方案

### 方案1: 使用 INSERT ... ON DUPLICATE KEY UPDATE (推荐)

**优点**: 性能最好，原子操作，MySQL原生支持
**缺点**: 依赖MySQL特性

```php
public function handle()
{
    try {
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
    } catch (\Exception $e) {
        Log::error("StatUserJob failed for user {$this->userId}: " . $e->getMessage());
        throw $e;
    }
}
```

### 方案2: 使用 Laravel 的 updateOrInsert

**优点**: Laravel原生方法，跨数据库兼容
**缺点**: 不是原子操作，在高并发下仍可能有问题

```php
public function handle()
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
                'u' => DB::raw('COALESCE(u, 0) + ' . $this->u),
                'd' => DB::raw('COALESCE(d, 0) + ' . $this->d),
                'updated_at' => time(),
                'created_at' => time()
            ]
        );
    } catch (\Exception $e) {
        Log::error("StatUserJob failed for user {$this->userId}: " . $e->getMessage());
        throw $e;
    }
}
```

### 方案3: 使用事务和行锁

**优点**: 最安全，完全避免并发问题
**缺点**: 性能较低，可能造成锁等待

```php
public function handle()
{
    try {
        DB::beginTransaction();

        $existing = DB::table('v2_stat_user')
            ->where('user_id', $this->userId)
            ->where('server_rate', $this->serverRate)
            ->where('record_at', $this->recordAt)
            ->where('record_type', $this->recordType)
            ->lockForUpdate()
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
    } catch (\Exception $e) {
        DB::rollback();
        Log::error("StatUserJob failed for user {$this->userId}: " . $e->getMessage());
        throw $e;
    }
}
```

## 数据清理步骤

### 1. 备份数据
```sql
CREATE TABLE v2_stat_user_backup AS SELECT * FROM v2_stat_user;
```

### 2. 清理重复数据
```sql
-- 查看重复记录
SELECT user_id, server_rate, record_at, record_type, COUNT(*) as count
FROM v2_stat_user 
GROUP BY user_id, server_rate, record_at, record_type 
HAVING COUNT(*) > 1;

-- 删除重复记录，保留ID最小的
DELETE t1 FROM v2_stat_user t1
INNER JOIN v2_stat_user t2 
WHERE t1.id > t2.id 
  AND t1.user_id = t2.user_id 
  AND t1.server_rate = t2.server_rate 
  AND t1.record_at = t2.record_at 
  AND t1.record_type = t2.record_type;
```

### 3. 合并重复数据（如果需要保留统计值）
```sql
-- 创建临时表存储合并后的数据
CREATE TEMPORARY TABLE temp_merged AS
SELECT 
    user_id, 
    server_rate, 
    record_at, 
    record_type,
    SUM(u) as total_u,
    SUM(d) as total_d,
    MIN(created_at) as created_at,
    MAX(updated_at) as updated_at
FROM v2_stat_user 
GROUP BY user_id, server_rate, record_at, record_type;

-- 删除原表数据
DELETE FROM v2_stat_user;

-- 插入合并后的数据
INSERT INTO v2_stat_user (user_id, server_rate, record_at, record_type, u, d, created_at, updated_at)
SELECT user_id, server_rate, record_at, record_type, total_u, total_d, created_at, updated_at
FROM temp_merged;
```

## 实施步骤

### 1. 立即修复（紧急）
```bash
# 1. 停止相关的队列处理器
php artisan queue:work --stop-when-empty

# 2. 清理失败的任务
php artisan queue:flush

# 3. 备份数据库
mysqldump -u username -p database_name v2_stat_user > v2_stat_user_backup.sql
```

### 2. 代码修改
1. 找到 `app/Jobs/StatUserJob.php` 文件
2. 替换 `handle()` 方法为上述方案1的代码
3. 测试修改后的代码

### 3. 数据清理
1. 执行数据清理SQL
2. 验证数据完整性
3. 重启队列处理器

### 4. 监控验证
```bash
# 重启队列
php artisan queue:work

# 监控日志
tail -f storage/logs/laravel.log | grep StatUserJob
```

## 预防措施

### 1. 队列配置优化
```php
// config/queue.php
'connections' => [
    'database' => [
        'driver' => 'database',
        'table' => 'jobs',
        'queue' => 'default',
        'retry_after' => 90,
        'after_commit' => false,
    ],
],
```

### 2. Job 去重机制
```php
class StatUserJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function uniqueId()
    {
        return "stat_user_{$this->userId}_{$this->serverRate}_{$this->recordAt}_{$this->recordType}";
    }
}
```

### 3. 数据库索引优化
```sql
-- 如果需要修改索引结构
ALTER TABLE v2_stat_user 
DROP INDEX server_rate_user_id_record_at,
ADD UNIQUE KEY unique_stat_record (user_id, server_rate, record_at, record_type);
```

### 4. 监控告警
- 设置数据库错误监控
- 配置队列失败任务告警
- 定期检查重复数据

## 测试验证

### 1. 单元测试
```php
public function test_stat_user_job_handles_duplicates()
{
    // 创建测试数据
    $job1 = new StatUserJob(1, 0, 1759593600, 'd', 100, 200);
    $job2 = new StatUserJob(1, 0, 1759593600, 'd', 150, 250);
    
    // 执行任务
    $job1->handle();
    $job2->handle();
    
    // 验证结果
    $record = DB::table('v2_stat_user')
        ->where('user_id', 1)
        ->where('record_at', 1759593600)
        ->first();
        
    $this->assertEquals(250, $record->u);
    $this->assertEquals(450, $record->d);
}
```

### 2. 压力测试
```php
// 并发测试脚本
for ($i = 0; $i < 100; $i++) {
    StatUserJob::dispatch(1, 0, time(), 'd', rand(1, 100), rand(1, 100));
}
```

## 总结

**推荐使用方案1**（INSERT ... ON DUPLICATE KEY UPDATE），因为：
1. 性能最优
2. 原子操作，完全避免竞态条件
3. MySQL原生支持，稳定可靠

**实施优先级**：
1. 🔥 立即停止队列，备份数据
2. 🔥 修改 StatUserJob 代码
3. ⚠️ 清理重复数据
4. ✅ 重启队列并监控
5. ✅ 添加预防措施