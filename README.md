# 网球赛事签表抽签服务（PHP）

一个无外部依赖的 PHP 抽签引擎 + JSON 服务 + 命令行演示 + 测试套件。
报名截止后，裁判长按排名确定种子，服务按照网球竞赛的标准种子档区完成抽签，
在**不破坏种子位置规则**的前提下，用带回溯的随机约束搜索尽量让同国选手在前几轮
不相遇；人数不足时轮空只给排名最高者；资格赛晋级者与幸运落败者在各自独立的
位置池里另抽；搜索走到死路时回溯重抽，全过程带种子与审计，可复现、可核验。

- 运行环境：PHP ≥ 8.1（开发与验证环境为 PHP 8.5.12，macOS）
- 依赖：**零第三方包**（自带 PSR-4 风格自动加载；`composer.json` 仅为元数据与脚本）
- 测试：`php tests/run.php`（12 组测试，内含 30 个随机字段性质测试，全部通过）
- 演示：`php bin/draw.php`（64 签位 / 16 种子 / 48 正赛 + 8 Q + 2 LL 的合成赛事）

---

## 1. 需求与实现对照

| 需求 | 实现 |
|---|---|
| 裁判长按排名定种子 | 默认按 `ranking` 升序取前 `seedCount` 名为种子；也支持 `config.seedPlayerIds` 传入裁判指定的种子名单（按名次顺序） |
| 1、2 号种子固定签表两端 | 1 号固定位置 `1`（顶端），2 号固定位置 `N`（底端），不可被搜索移动 |
| 3、4 号随机落进两个半区指定位置 | 档区槽位 `{N/2, N/2+1}`（分别在上下半区内侧），两名种子在该集合上做均匀随机双射 |
| 往后种子按档抽进对应区段 | 5–8 号 → 四个四分区块锚点 `{N/4,N/4+1,3N/4,3N/4+1}`；9–16 → 八个 16 分区块锚点；17–32 依此类推。统一公式见下 |
| 同国选手尽量前几轮不相遇 | 把“同国对”按最早可能相遇轮次记成冲突向量 `[R1,R2,…]`，字典序最小化；`strict-r1` 策略先把“首轮无同国”当硬约束求解，不可行再放松（审计留痕） |
| 人数不足、轮空只给排名最高的人 | 轮空数 `B = N − 参赛人数`；`B` 个 BYE 标记的首轮搭档恰好是排名最高的 `B` 名选手；种子中的轮空者沿用其种子位、BYE 落在首轮搭档；非种子轮空者通过“轮空锚点”随机选择空首轮比赛 |
| 资格赛晋级者 / 幸运落败者位置另抽 | 两类选手各自进入独立的、地理分散的预留池，单独洗牌抽签（`qualifierDraw` / `luckyLoserDraw`），但仍计入全局同国冲突优化 |
| 前面抽完后面可能无解，要回溯重抽 | 求解器用 MRV 变量排序 + 候选过滤 + 逐位 apply/undo 的 chronological backtracking + 节点预算；单次尝试内回溯；外层多次独立随机尝试（新种子）重抽，取最优；所有尝试写入审计 |
| 回溯不破坏随机公平 | 所有随机决策走同一棵可播种 RNG（xorshift32 + 无偏拒绝采样 + Fisher–Yates）；主种子可指定，**相同输入 + 相同种子得到完全相同的签表**；回溯只在等价候选中搜索，不手工指定选手去向；多次尝试按客观冲突向量选优，对所有国家一视同仁 |
| 同国分开与种子位置冲突的取舍 | 见第 2 节的明确决策 |
| PHP 服务形态 | `public/index.php` 提供 JSON API（`POST /draw`、`GET /health`）；`bin/draw.php` 提供 CLI；核心是 `TennisDraw\Draw\DrawEngine` 库，可直接嵌入协会现有系统 |

---

## 2. 关键取舍决策（同国分离 vs 种子位置）

种子档区是竞赛规则/抽签仪式的硬骨架，同国回避是“尽量”的软目标。
本服务的优先级如下，且全部可在审计中复核：

1. **种子几何不可让渡。** 1/2 端位、3/4 跨半区随机位、各档区段槽位是硬约束，
   任何同国优化都不能移动种子出其档区（校验器逐一种子核对槽位集合）。
2. **在规则允许的全部随机空间内做同国优化：**
   - 每一档内部“种子 ↔ 档区槽位”的随机分配；
   - 非种子正赛选手在剩余位置上的回溯排布；
   - Q / LL 各自池内的随机分配；
   - 以上各阶段的随机顺序与多次重抽。
   搜索以“最早相遇轮次”的冲突向量为字典序目标：**先最小化首轮同国对数，
   再第二轮，再第三轮……**（比拍权重更严谨，不会出现“为减少 R2 而增加 R1”）。
3. **`strict-r1` 的可行性分级。** 默认策略先要求首轮零同国（硬过滤 + 回溯）。
   若该场地球员国家分布使首轮分离数学上不可能（例如 4 签位全是同一国家），
   或节点预算内未找到完整解，自动降级为纯字典序优化，并在
   `audit.attempts[].relaxedToSoft=true` 与 `warnings` 中记录，而不是产出非法签表。
4. **轮空规则优先于同国回避。** 轮空只按排名授予；轮空比赛不产生同国对阵，
   其位置由种子位/排名决定，不参与同国交换。
5. **Q/LL 的“另抽”是独立仪式阶段，但不是优化孤岛。** 它们先在分散池内独立随机
   落位，随后与全体选手一起接受冲突度量；交换优化只在同一池/同一可移动类别内
   进行，不会破坏“Q 只能在 Q 池、LL 只能在 LL 池”的隔离。
6. **选优与公平的边界。** 多次随机尝试取冲突向量最优者，等价于“在规则允许的
   随机抽签中，以同国回避为客观标准筛选结果”；每一次尝试的种子、搜索节点数、
   回溯次数、代价向量都记录在案，裁判长可凭主种子复现全过程。若协会要求
   “纯仪式随机、不做任何选优”，把 `maxAttempts=1` 且 `policy=optimize` 即可，
   引擎仍是同一个带回溯的合法抽签。

---

## 3. 签表模板公式

位置编号 `1..N`（`N=2^k`）按淘汰赛叶子顺序排列，首轮比赛为相邻对
`(1,2),(3,4),…,(N-1,N)`。

- 种子 `1 → {1}`，种子 `2 → {N}`。
- 对档大小 `m ∈ {2,4,8,…,S/2}`（该档包含种子名次 `m+1 … 2m`），令 `q = N/m`，
  该档的指定槽位集合为

  ```
  { t·q, t·q+1 | t = 1,3,5,…,m−1 }
  ```

  例：`N=128, S=32`：

  | 种子 | 允许位置集合 |
  |---|---|
  | 1 | `1` |
  | 2 | `128` |
  | 3–4 | `64, 65` |
  | 5–8 | `32, 33, 96, 97` |
  | 9–16 | `16,17,48,49,80,81,112,113` |
  | 17–32 | `8,9,24,25,40,41,56,57,72,73,88,89,104,105,120,121` |

  各档集合互不相交，且没有两个种子槽位互为首轮搭档（测试专门断言）。
  该结构保证：若高种子全部获胜，1 号与 2 号只可能决赛相遇，1 号与 3/4 号
  可能半决赛相遇，与 5–8 号可能四分之一决赛相遇，依此类推——与 ITF/ATP/WTA
  标准种子排布的轮次深度一致。

两个槽位 `a,b` 的“最早可能相遇轮次”：

```
r(a,b) = bitLength((a−1) XOR (b−1)) = floor(log2((a−1) XOR (b−1))) + 1
```

首轮相邻对 `r=1`，同一 4 块内的不同首轮对 `r=2`，依此类推。

---

## 4. 求解与重抽流程

`DrawEngine::draw($players, $config)` 每次调用运行若干**独立尝试**：

1. **定种子**：排名排序自动取前 `S`，或使用裁判指定名单。
2. **种子抽签**：1/2 固定；每个档把该档名次选手与档区槽位做均匀随机双射
   （Fisher–Yates，RNG 由本次尝试种子驱动）。
3. **轮空规划**：`B=N−P`；取全体选手中排名最高的 `B` 人为轮空获得者。
   - 获得者若是种子：在其模板槽位的首轮搭档放 `BYE`；
   - 否则：从“两个槽都空”的首轮比赛中随机选比赛、随机朝向，放入锚点选手与 `BYE`。
   - 槽位账目在代码中严格核算（空槽数 == 待排选手数），不符直接报错。
4. **Q / LL 单独抽签**：从剩余空槽中用分段均匀法选出地理分散的预留池，
   分别洗牌分配 Q、LL 选手（扣除已作为轮空锚点的极少数情形）。
5. **回溯求解正赛剩余位置**（`BacktrackingSolver`）：
   - 变量 = 空槽，值域 = 未就位的直接报名选手；
   - MRV：每步选合法候选最少的槽（并列随机），让死路尽早暴露；
   - 候选按“增量冲突向量”字典序排序，加 RNG 抖动保证探索多样性；
   - `strict-r1` 下过滤掉会产生 `r≤1` 同国对的候选；
   - 逐位 apply / undo，是真正的年代序回溯；
   - 找到完整解后维护最优快照，分支限界剪枝；节点预算 + 解数量上限保证单次尝试有界。
6. **交换打磨**（`SwapImprover`）：在同一可移动类别（普通正赛槽 / Q 池 / LL 池）
   内交换两名选手，仅当冲突向量字典序变优才接受；结构规则因此天然不受影响。
7. **选优与校验**：所有尝试按最终冲突向量取最优；`DrawValidator` 独立核对
   全员唯一入表、种子档区、轮空集合与邻接、Q/LL 池隔离等全部硬规则，
   不过校验则抛出含全部问题的 `DrawException`。

每次尝试的种子由主种子经 RNG 流派生；主种子未给定时用 `random_int` 生成。
结果中的 `audit` 包含主种子、每次尝试的种子/策略/硬约束轮次/是否放松/
节点数/回溯数/解数/预算是否触顶/交换次数/代价向量/耗时。

规模参考（本机 PHP 8.5）：64 签位 24 次尝试约 1.4s；128 签位 32 种子、
120 人、4 次尝试约 1.4s（单次约 0.3–0.4s），校验全部通过，典型结果
`R1=0, R2=0`。

---

## 5. 快速使用

### 5.1 命令行演示

```bash
php tests/run.php                      # 跑测试
php bin/draw.php                       # 内置 64 签位合成赛事，文本签表
php bin/draw.php --json                # 输出完整 JSON
php bin/draw.php --seed=20261205       # 指定主种子（可复现）
php bin/draw.php --attempts=32         # 更多次重抽选优
php bin/draw.php --policy=optimize    # 不设首轮硬约束，纯字典序优化
php bin/draw.php --file=examples/draw-request.json
php bin/draw.php --help
```

文本输出包含：种子安置表、轮空名单、Q/LL 单独抽签、全部首轮对阵
（`⚠同国` 标记）、分轮冲突统计与明细、回溯审计、规则校验结论。

### 5.2 JSON 服务

```bash
php -S 127.0.0.1:8090 public/index.php
```

```bash
curl -s http://127.0.0.1:8090/health

curl -s -X POST http://127.0.0.1:8090/draw \
  -H 'Content-Type: application/json' \
  --data-binary @examples/draw-request.json
```

请求体：

```json
{
  "tournament": { "name": "春季公开赛" },
  "config": {
    "bracketSize": 32,          // 2 的幂：8/16/32/64/128/256
    "seedCount": 8,            // 2 的幂，<= bracketSize；缺省 = min(32, N/4) 向下取幂且 >=2
    "policy": "strict-r1",      // strict-r1（默认）| optimize
    "maxAttempts": 16,         // 独立随机重抽次数
    "nodeBudget": 8000,        // 单次回溯节点上限
    "masterSeed": 20261205,    // 省略则随机；给定后结果可复现
    "targetEarlyRounds": 1,    // 前 k 轮冲突为 0 即提前停止；null = 跑满 attempts
    "seedPlayerIds": ["P001","P002"]  // 可选：裁判指定种子（按名次）
  },
  "players": [
    { "id": "P001", "name": "L. Moreau", "country": "FRA",
      "ranking": 1, "entryType": "direct" }
  ]
}
```

`player.entryType`：`direct`（正赛，含外卡）/ `qualifier`（Q）/
`lucky_loser`（LL）；`ranking` 为越小越好的数字，`null` 排在最后。
Q、LL 人数由输入数据决定，不需要在 config 里声明。

响应：`{ "ok": true, "result": { ... } }`，`result` 关键字段：

- `drawId` / `masterSeed` / `generatedAt`
- `slots[]`：每个位置的占用者、是否 BYE、玩家对象、槽位类别
- `seedPlacements[]`：名次、玩家、位置、档区、fixed/random
- `byePlan`：`count`、`recipientIds`（按排名顺序）、`markers`、`anchors`
- `qualifierDraw` / `luckyLoserDraw`：`poolSlots` 与 `assignments`
- `rounds[]`：逐轮对阵树（首轮含双方玩家，后续轮含子比赛 id）
- `countryConflictCost`：`{1:n1,2:n2,…}`；`countryConflicts[]`：逐条同国对
- `audit`：主种子、每次尝试的完整搜索统计与代价、规则说明
- `warnings[]`：放松约束 / 触及预算等提示

错误：输入或规则校验失败返回 `422`，体为
`{ "ok":false, "error":"…", "errors":["…"] }`；服务内部错误返回 `500`。
已带 CORS 头与 `OPTIONS` 预检，可直接被协会前端调用。

### 5.3 作为库集成

```php
require '/path/to/src/autoload.php';

use TennisDraw\Draw\DrawEngine;
use TennisDraw\Draw\DrawConfig;

$result = (new DrawEngine())->draw($players, new DrawConfig(
    bracketSize: 128,
    seedCount: 32,
    policy: DrawConfig::POLICY_STRICT_R1,
    maxAttempts: 24,
    masterSeed: $publicDrawSeed,   // 仪式现场可由裁判/公证方提供随机种子
));

if ($result->warnings) { /* 记录放松/预算提示 */ }
$json = $result->toJson();          // 持久化或返回前端
```

`DrawResult` 是只读数据对象；`DrawValidator::errors($result): string[]`
可在落库前再做一次独立核验；`BracketRenderer::render($result)` 生成文本签表。

---

## 6. 目录结构

```
├── composer.json               # 元数据 + composer 脚本（test/demo），无依赖
├── bin/draw.php                # CLI 演示 / --file / --json
├── public/index.php            # JSON API 前端控制器（php -S / FPM 入口）
├── examples/draw-request.json  # 可直接 curl / --file 的示例请求
├── src/autoload.php            # PSR-4 风格自动加载（无需 composer install）
├── src/Draw/
│   ├── Rng.php                 # 可播种 xorshift32 + 无偏洗牌
│   ├── Player.php              # 选手值对象 / 类型 / 排名比较
│   ├── DrawConfig.php          # 配置与默认值
│   ├── DrawException.php       # 带错误列表的领域异常
│   ├── BracketTemplate.php     # 签位模板公式、搭档、LCA 轮次、分散选池
│   ├── CostVector.php          # 字典序冲突向量
│   ├── SolverState.php         # 搜索可变状态
│   ├── SolverOutcome.php        # 单次求解结果 DTO
│   ├── BacktrackingSolver.php   # MRV + 回溯 + 分支限界
│   ├── SwapImprover.php         # 同类别交换打磨
│   ├── BracketBuilder.php      # 轮次/对阵树构建
│   ├── DrawValidator.php       # 独立规则校验器（测试与引擎共用）
│   ├── DrawResult.php          # 结果 DTO + JSON 序列化
│   ├── BracketRenderer.php     # 中文文本签表
│   └── DrawEngine.php           # 编排：种子→轮空→Q/LL→回溯→打磨→选优→校验
└── tests/
    ├── TestKit.php             # 零依赖断言/测试框架
    ├── DrawEngineTest.php      # 12 组测试（模板几何、轮空、池、放松、性质测试…）
    └── run.php                 # php tests/run.php
```

---

## 7. 测试覆盖

`php tests/run.php`（退出码 0/1，可接入 CI）：

- 128/32 与 64/16 模板逐档槽位、集合不交、无种子互为首轮搭档、LCA 数学；
- 完整抽签合法 + 同种子逐位复现 + 异种子正常产出；
- 轮空集合 == 排名最高 B 人，且每个轮空者首轮搭档为 BYE；
- `B > seedCount` 时非种子轮空锚点路径；
- Q/LL 独立池隔离、池位不与种子/轮空重叠；
- 可行场景下 `strict-r1` 得到 `R1=0` 且审计为严格未放松；
- 全同国不可行场景下严格搜索失败并自动放松、产出合法最优解、审计留痕；
- 交换打磨确实消除可避免的首轮同国对；
- 示例 JSON 文件可完整出签；
- 30 个随机字段（N=8/16/32、随机种子数/国家分布/Q/LL/策略）全部通过校验器，
  且代价向量与冲突明细计数一致、每位选手恰好入表一次；
- 输入校验：人数超签位、种子数超过直接报名人数、非 2 次幂签位均被拒绝。

---

## 8. 生产集成建议（本次范围之外的延伸点）

- 持久化：把 `masterSeed`、请求快照、`result.toArray()`、审计写入赛事库；
  抽签现场可用硬件随机数/公证种子作为 `masterSeed`，之后任何人可凭种子复算核验。
- 多赛事/多场地：`DrawConfig` 已参数化；可在 `DrawEngine` 外加赛事表与权限。
- 时间预算：当前用节点预算限流；超大签位（256）可再加 `microtime` 截止与
  增量持久化。
- 外卡（wildcard）目前归入 `direct`；如需 WC 固定位置，可仿照 Q/LL 增加池类型。
- 与赛程/比分系统对接：`rounds[].id`（如 `R3-M2`）可直接作为比赛编码。
