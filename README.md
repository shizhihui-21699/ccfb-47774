# 网球赛事签表抽签服务（PHP）

面向网球协会的赛事签表（draw）抽签后端：报名截止后按排名定种子，完成标准种子档位落位、
轮空分配、同国选手分离、资格赛/幸运落败者分抽，并提供**回溯重抽、检查点回滚、审计复现**能力。

- 纯 PHP 8.2+，**零第三方依赖**（不需要 `composer install` 即可运行；`composer.json` 仅提供 PSR-4 与脚本）。
- 自带零依赖测试运行器：`php tests/run.php`（32 个用例，含统计公平性、200 组随机压力、HTTP 路由）。
- 提供 CLI 演示、JSON HTTP API、文件持久化；存储层可替换为 MySQL/Redis。

---

## 1. 规则如何落地

签位总数 `S` 必须是 2 的幂（8/16/32/64/128…）。槽位用 0-based `slot`，印刷位置 = `slot + 1`。

| 业务规则 | 实现 |
|---|---|
| 裁判长按排名定种子 | `DrawValidator::rankedPlayers()` 按 `ranking` 升序（无排名垫底）、id 兜底；前 `seedCount` 名为种子，种子序号即排名序 |
| 1、2 号种子固定签表两端 | 1 号 → 槽 `0`（位置 1），2 号 → 槽 `S-1`（位置 S），固定阶段直接落位，优化器中为独立单例交换类，**永不可移动** |
| 3、4 号随机进两个半区指定位置 | 档集合 `{S/2-1, S/2}`（S=32 即槽 15/16 = 印刷位置 16/17），档内均匀随机分配 |
| 5-8、9-16… 按档抽进对应区段 | `Bracket/SeedPlacement.php` 用递归块边界构造各档集合：S=32 时 5-8 档 `{7,8,23,24}`，9-16 档 `{3,4,11,12,19,20,27,28}` |
| 人数不足，轮空只给排名最高者 | 轮空数 `B = S - P`；轮空获得者 = 排名前 B；轮空槽是其首轮搭档 `slot XOR 1`；配对层保证没有“首轮双轮空”。要求 `P ≥ S/2`，否则给出推荐签位并报错 |
| 同国选手前几轮尽量不相遇 | 代价向量 `c[1..k]`：`c[h]` = 同国选手对中“最早可能在第 h 轮相遇”的对数（`h = bitLength(slotA XOR slotB)`）。按**字典序**最小化（先压首轮 c1，再压次轮 c2…） |
| 资格赛/幸运落败者位置另抽 | 三种身份 `direct / qualifier / lucky_loser` 各自独立批次、独立 RNG 子流、独立审计阶段 |
| 前面抽完后面可能无解 | 三层回溯：批次内 MRV 完整回溯 CSP → 保护深度阶梯整管线重抽 → 仪式会话检查点回滚/单阶段 nonce 重抽 |
| 回溯重抽不破坏随机公平 | 主种子由 `random_bytes`（CSPRNG）生成并记录；所有随机数经可复现的 xorshift128 子流；重抽用新主种子或 nonce 派生全新子流；`replay` 可逐位复现并校验 sha256 |

### 关键取舍：同国分离 vs 种子位置冲突（本服务的决策）

题目让我们在二者冲突时定取舍，本服务采用如下**优先级**，并把每次放宽写入审计记录 `policy` 与 `ladder`：

1. **种子档位区段是硬规则（公平底线）**。任何同国回避都不得让种子跨档、跨指定区段；1/2 号两端绝对固定。
   种子档内的抽签保持随机（CSP 合法值均匀洗牌），不按国籍挑位置。
2. **轮空规则是硬规则**。轮空只给排名前 B，轮空对结构不可破坏；优化交换也必须保持“轮空角色”不变。
3. **同国分离是分层优化目标，不是无条件硬约束**：
   - 先尝试保护深度 `D = targetProtectionDepth`（默认 1 = 每个首轮对同国 ≤1 人，即**首轮绝不同国**；
     设为 2 则要求每个 4 签位小区至多 1 同国，即前两轮都不相遇）。CSP 在该深度下求可行落位。
   - 数学上不可行（例如一国人数超过深度 D 的区段数，或轮空结构导致容量不足）或搜索预算触顶时，
     自动按 `D → D-1 → … → 0` 阶梯重抽，每一步失败原因都记录在 `record.ladder`。`D=0` 表示不做硬保护，
     仅靠后续交换优化压低代价。
   - 构造完成后，`SwapOptimizer` 在**严格等价类内部**做字典序代价下降的随机爬山 + 随机重启：
     可交换的只有「同一种子档且轮空角色相同的两个种子」「轮空批次内部」「同一身份批次内部」。
     交换不跨档、不跨轮空角色、不跨批次，因此所有硬结构不变；优化前后代价与每条交换都留在 `record.optimization`。
4. 于是当“同国分开”与“种子固定位置”冲突时，**种子结构与轮空规则优先**；引擎在合法空间内把同国相遇
   压到最低，并如实报告 achieved depth 与代价向量，而不是偷偷移动种子或伪造“无冲突”。

> 现实中极端集中（如 128 签里某国 24 人且大量轮空）可能使“首轮不同国”在结构上不可能；
> 压力测试中这类场景会阶梯到 D=0 并在记录中留痕，签表依然合法、可复现。

---

## 2. 快速开始

```bash
php -v            # 需要 PHP >= 8.2（开发环境为 8.5）
php tests/run.php # 运行全部 32 个测试用例（约 1 秒）
php bin/draw.php demo                      # 用 examples/sample_request.json 跑示例并打印签表
php bin/draw.php demo examples/sample_request.json 0123456789abcdef0123456789abcdef
                                          # 固定种子，结果可逐位复现
```

CLI 还支持：

```bash
php bin/draw.php draw <request.json> [seedHex]   # 对任意请求抽签并打印
php bin/draw.php replay var/draws/draw_xxxx.json # 复现历史记录并输出 verified
```

### 启动 HTTP 服务

```bash
php -S 127.0.0.1:8791 -t public public/index.php
# 或 composer http
```

```bash
curl -s http://127.0.0.1:8791/healthz

curl -s -X POST http://127.0.0.1:8791/api/draws \
  -H 'Content-Type: application/json' \
  --data-binary @examples/sample_request.json | php -r 'echo json_decode(stream_get_contents(STDIN),true)["id"];'

bash tests/http_smoke.sh http://127.0.0.1:8791   # 完整 HTTP 端到端冒烟
```

运行产物默认写入仓库根的 `var/draws/*.json` 与 `var/sessions/*.json`（已在 `.gitignore`）；
可用环境变量 `TENNIS_DRAW_VAR_DIR` 改目录。

---

## 3. HTTP API

所有请求/响应均为 JSON（`Content-Type: application/json; charset=utf-8`）。错误体：
`{"error":"<错误码>","message":"..."}`，状态码：配置/请求错误 400，记录/会话不存在 404，
约束无解/会话状态冲突 409，服务端校验/存储错误 500。

### 一次性抽签

`POST /api/draws`

请求体（字段均可部分省略，见 `examples/sample_request.json`）：

```json
{
  "eventId": "evt-001",
  "eventName": "2026 城市网球公开赛",
  "seed": "可选，32位hex；省略则用 CSPRNG 生成",
  "config": {
    "drawSize": 32,
    "seedCount": 8,
    "targetProtectionDepth": 1,
    "optimize": true,
    "optimizerPasses": 24,
    "optimizerRestarts": 6,
    "searchNodeLimit": 20000
  },
  "players": [
    {"id":"p01","name":"林浩","country":"CHN","ranking":1,"role":"direct"},
    {"id":"q01","name":"...","country":"JPN","ranking":40,"role":"qualifier"},
    {"id":"ll01","name":"...","country":"ESP","ranking":35,"role":"lucky_loser"}
  ],
  "luckyLoserPool": []
}
```

- `role` 省略或 `direct/正赛` 等别名均可（见 `Model/EntryRole`）。
- `seedCount` 省略时按网球惯例取 `min(drawSize/4, 人数)`。
- 返回 `201 DrawRecord`（结构见第 6 节）。

其他端点：

| 方法与路径 | 说明 |
|---|---|
| `GET /healthz` | 健康检查 |
| `GET /api/draws` | 全部抽签记录摘要 |
| `GET /api/draws/{id}` | 完整记录 |
| `POST /api/draws/{id}/redraw` | 用同一请求**全新随机种子**重抽，新记录 `redrawOf` 指向旧记录 |
| `POST /api/draws/{id}/replay` | 用记录种子重跑管线，返回 `{verified, checksum, expectedChecksum, assignmentMatch, depthAchieved}` |
| `POST /api/draws/{id}/verify` | 仅校验记录自身 sha256 `checksumMatches` |

### 仪式分步会话（裁判现场逐档抽 + 回溯）

会话状态在每个请求后持久化到 `var/sessions/{id}.json`，因此 PHP 无状态请求之间可继续。

| 方法与路径 | 说明 |
|---|---|
| `POST /api/sessions` | 同 `POST /api/draws` 请求体；创建会话，返回 `status`（计划阶段 `plan`、已完成 `drawn`、`nextStage`） |
| `GET /api/sessions/{id}` | 会话进度 |
| `POST /api/sessions/{id}/next` | 抽下一阶段（固定种子 → 3/4 档 → 5-8 档… → 轮空批次 → 各身份批次）；返回 `{status, stage}`。无解时 409 且进度不变 |
| `POST /api/sessions/{id}/rollback` | body `{"stageId":"seed-tier-2"}`：回滚到该阶段**之前**（丢弃该阶段及其后全部结果，记入 `redrawLog`） |
| `POST /api/sessions/{id}/redraw-last` | 回滚最后一个阶段并用 **nonce+1 的全新 RNG 子流**立即重抽 |
| `POST /api/sessions/{id}/finalize` | 全部阶段完成后做硬规则校验 + 同国优化，生成并持久化 `mode:"staged"` 的正式 `DrawRecord`（201） |

阶段 id 示例：`seed-fixed`、`seed-tier-2`（3-4 档）、`seed-tier-3`（5-8 档）、`field-bye`、
`role-direct`、`role-qualifier`、`role-lucky_loser`。

---

## 4. 作为 PHP 库使用

```php
require __DIR__ . '/vendor/autoload.php'; // 若用 composer 安装；本仓库也可 require src/bootstrap.php

use TennisDraw\Model\DrawRequest;
use TennisDraw\Draw\DrawService;
use TennisDraw\Storage\FileDrawRepository;

$request = DrawRequest::fromArray($jsonArray);
$service = new DrawService(new FileDrawRepository('/path/to/var')); // 不传仓库则只返回不持久化

$record = $service->generate($request);          // 正式抽签（种子自动 CSPRNG）
echo $record->toArray()['checksum'];

$verification = $service->replay($record);       // 审计复现
// ['verified' => true, 'assignmentMatch' => true, ...]

$newRecord = $service->redraw($record);          // 独立重抽，$newRecord->redrawOf === $record->id
```

仪式会话：

```php
use TennisDraw\Draw\StagedDrawSession;

$session = StagedDrawSession::start($request, /* seed */ null);
while (!$session->status()['complete']) {
    $session->next();                 // 每一步都可用 try/catch InfeasibleDrawException 处理无解
}
$record = $session->finalize($service, $repository);
```

接数据库：实现 `TennisDraw\Storage\DrawRepository`（`save/find/all/saveSession/findSession`）
即可把记录与会话放到 MySQL/Redis；`ApiRouter` 只依赖该接口。

---

## 5. 架构与核心算法

```
src/
  Model/            Player / DrawConfig / DrawRequest / EntryRole（值对象、JSON 构造）
  Random/           Rng 接口、XorShiftRng(xorshift128+fork)、SecureSeed(CSPRNG)
  Bracket/          BracketGeometry（配对/相遇轮次/区段）、SeedPlacement（标准档位表）、SeedTier
  Draw/
    DrawService     门面：prepare → 深度阶梯 solve → runPipeline → buildRecord；replay/redraw
    StagePlacer     各阶段落位（固定种子/随机档/轮空批次/身份批次）与轮空配对约束
    BatchAssigner   单批次 MRV 回溯 CSP（all-different + 深度 D 同国容量 + 自定义配对约束）
    SeparationCost  字典序代价向量、交换增量 O(P)
    SwapOptimizer   等价类内随机爬山 + 随机重启（只接受字典序改善）
    AssignmentState 分配状态、轮空标记、交换类键、快照/恢复、交换时同步轮空归属
    DrawValidator   出签前后的全部硬规则校验
    StagedDrawSession 仪式分步会话（可序列化、检查点、rollback/redraw-last）
    DrawRecord      审计记录 DTO + sha256 checksum + 序列化
  Http/ApiRouter.php       无框架 JSON 路由
  Storage/          DrawRepository 接口 + FileDrawRepository（原子写 JSON）
  Cli/BracketPrinter.php  终端签表报告
bin/draw.php        CLI 入口
public/index.php    HTTP 入口（PHP 内置服务器 / php-fpm 均可）
tests/              零依赖运行器 + 32 用例 + http_smoke.sh
```

**回溯与公平性的关系**（关键设计）：

- 批次 CSP 的变量选择用 MRV（合法槽最少的选手先放，减少搜索树），合法值用 RNG 均匀洗牌且
  搜索是**完整**的（所有合法值都会尝试），因此满足硬约束的分配都有正概率，不是“失败后整条随机重来”的偏置重试。
- 保护深度阶梯是策略性放宽：先求最强分离目标，证明/预算判定不可行才降 D，全过程进 `ladder`。
- 会话重抽通过 `fork('stage-'.$id, $nonce)` 的 nonce 派生新子流；nonce 单调递增，
  所以回滚后重抽是一次独立均匀抽签，旧随机序列不会被复用。
- 每条记录保存主种子、每个阶段的子流种子（`phases[].rngStreamSeed`）、搜索节点数、
  阶梯、优化交换日志与 checksum；`replay` 用相同种子与规范化输入（按 id 排序）重跑同一确定性管线，
  比对 checksum 与槽位映射。测试 `FuzzAndAuditTest` 对 24 组随机场景逐一 replay，
  `FairnessTest` 用 4000/2400 次统计验证 3-4 档与 5-8 档边缘分布均匀（容差 ±0.05/±0.06）。

**性能**：单次抽签通常 <50ms；极端集中的无解深度由 `searchNodeLimit`（默认 2 万节点）兜底，
实测 S=128 最难场景端到端约 0.6s（含两级预算耗尽的深度尝试），100 组随机压力（含 replay）约 5s。

---

## 6. DrawRecord 关键字段

```jsonc
{
  "schema": "tennis-draw/1",
  "id": "draw_xxxxxxxxxxxxxxxx",
  "seed": "32位hex 主种子",
  "mode": "one-shot | staged",
  "redrawOf": null,
  "request": { /* 规范化后的输入快照 */ },
  "config": { "drawSize": 32, "seedCount": 8, "targetProtectionDepth": 1, ... },
  "entries": [ /* 规范化名单 */ ],
  "assignment": [
    { "slot": 0, "position": 1, "playerId": "p001", "name": "林浩", "country": "CHN",
      "seedRank": 1, "phase": "seed-fixed", "swapClass": "fixed-slot-0", "byeRecipient": true, "bye": false },
    { "slot": 1, "position": 2, "playerId": null, "bye": true,
      "byeRecipientPlayerId": "p001", "partnerPosition": 1, ... }
    // 每个槽位一行，共 S 行
  ],
  "byes": [ { "byePosition": 2, "playerId": "p001", "recipientPosition": 1, "seedRank": 1, ... } ],
  "cost": { "1": 0, "2": 0, "3": 4, "4": 12, "5": 26 }, // 注意 JSON 中键为字符串
  "phases": [ { "phase": "seed-tier-2", "title": "3-4号种子档", "rngStreamSeed": "...", "searchNodes": 3, "draw": [...] } ],
  "ladder": [ { "depth": 1, "status": "success" } ],
  "policy": { "tradeoff": "...", "protectionDepthAchieved": 1, ... },
  "optimization": { "acceptedSwaps": 26, "costBefore": {...}, "costAfter": {...}, "swapLog": [...] },
  "checksum": "sha256(canonical(config, entries, assignmentCore))"
}
```

---

## 7. 部署说明

- **PHP 内置服务器**（开发/演示）：`php -S 127.0.0.1:8791 -t public public/index.php`。
- **Nginx + PHP-FPM**：文档根指向 `public/`，把所有请求 rewrite 到 `index.php`：
  ```nginx
  root /path/to/workspace/public;
  location / { try_files $uri /index.php$is_args$args; }
  location ~ \.php$ { fastcgi_pass unix:/run/php/php8.2-fpm.sock; include fastcgi_params; fastcgi_param SCRIPT_FILENAME $document_root/index.php; }
  ```
  确保 `var/` 对 PHP 运行用户可写（或设置 `TENNIS_DRAW_VAR_DIR` 到可写目录）。
- 生产建议：把 `FileDrawRepository` 换成数据库实现；抽签是低频裁判操作，可在管理后台加鉴权与操作日志；
  主种子生成已用 `random_bytes`，无需额外随机源。
- 时间戳使用 `Asia/Shanghai`（`src/bootstrap.php` 设置），可按协会所在地调整。

## 8. 测试

```bash
php tests/run.php                 # 32 用例：几何/种子表、统计公平、轮空、同国分离、
                                  # 阶梯回溯、模糊不变量+replay、会话回滚重抽、HTTP 路由
bash tests/http_smoke.sh          # 需先启动服务；真实 HTTP 端到端冒烟
```

测试覆盖的关键不变量（每次生成后由 `DrawValidator` 再独立校验，测试中也显式断言）：

- 每个选手恰好一个槽、每槽至多一人；`assignment` 恰好 S 行；
- 1/2 号永远在位置 1/S；各档种子只落在档位集合内；
- 轮空数 = S−P，获得者恰为排名前 B，轮空槽与其搭档选手一致，无双轮空对；
- 开启 D=1 且可行时 `cost[1] === 0`；极端集中时阶梯到 D=0 且 `ladder` 留痕；
- 同种子两次生成 checksum 相同；`replay` 的 `verified=true`；篡改记录后校验失败；
- 会话 12 次末阶段重抽能覆盖 3/4 档两个位置（随机性），回滚后可完成并生成可校验记录。
