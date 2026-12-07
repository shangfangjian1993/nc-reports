#!/usr/bin/env php
<?php
/**
 * OpenAPI Spec Generator
 * 
 * 从路由定义和控制器注解生成 OpenAPI 3.0 规范。
 * 用法: php scripts/generate-openapi.php [output-file]
 */

require_once __DIR__ . '/../vendor/autoload.php';

const ROUTES_FILE = __DIR__ . '/../reports/appinfo/routes.php';
const CONTROLLERS_DIR = __DIR__ . '/../reports/lib/Controller';
const OUTPUT_FILE = __DIR__ . '/../reports/openapi.yaml';

/**
 * 从路由文件解析路由信息
 */
function parseRoutes(): array {
    $routesContent = file_get_contents(ROUTES_FILE);
    preg_match_all(
        "/\['name'\s*=>\s*'([^']+)',\s*'url'\s*=>\s*'([^']+)',\s*'verb'\s*=>\s*'([^']+)'/",
        $routesContent,
        $matches
    );
    
    $routes = [];
    for ($i = 0; $i < count($matches[0]); $i++) {
        $routes[] = [
            'name' => $matches[1][$i],
            'url' => $matches[2][$i],
            'verb' => $matches[3][$i],
        ];
    }
    return $routes;
}

/**
 * 扫描控制器目录，提取基本的 OA 注解
 */
function scanControllers(): array {
    $operations = [];
    $controllers = glob(CONTROLLERS_DIR . '/*.php');
    
    foreach ($controllers as $controllerFile) {
        $source = file_get_contents($controllerFile);
        if (strpos($source, 'OA\\') === false) {
            continue;
        }
        
        $operations = array_merge($operations, extractAnnotationsFromSource($source, basename($controllerFile)));
    }
    
    return $operations;
}

/**
 * 查找匹配的右括号/右方括号位置
 */
function findMatchingBracket(string $str, int $startPos, string $openChar, string $closeChar): int {
    $depth = 0;
    $len = strlen($str);
    for ($i = $startPos; $i < $len; $i++) {
        if ($str[$i] === $openChar) {
            $depth++;
        } elseif ($str[$i] === $closeChar) {
            $depth--;
            if ($depth === 0) {
                return $i;
            }
        }
    }
    return -1;
}

/**
 * 提取平衡的括号内容
 */
function extractBalanced(string $str, int $startPos): ?array {
    if ($startPos >= strlen($str)) return null;
    $openChar = $str[$startPos];
    $closeChar = ($openChar === '(') ? ')' : (($openChar === '[') ? ']' : '}');
    $endPos = findMatchingBracket($str, $startPos, $openChar, $closeChar);
    if ($endPos === -1) return null;
    return [
        'content' => substr($str, $startPos + 1, $endPos - $startPos - 1),
        'endPos' => $endPos,
    ];
}

/**
 * 简单解析属性（仅处理简单值，不处理嵌套对象）
 */
function parseSimpleAttributes(string $attrStr): array {
    $attrs = [];
    
    // 先提取 description（在 responses 之前）
    if (preg_match('/description:\s*[\'"]([^\'"]+)[\'"]/', $attrStr, $m)) {
        $attrs['description'] = $m[1];
    }
    
    // 简单的键值对解析
    $pattern = '/(\w+):\s*([\'"][^\'"]*[\'"]|\[[^\]]*\]|[^,\)]+)/';
    preg_match_all($pattern, $attrStr, $matches, PREG_SET_ORDER);
    
    foreach ($matches as $match) {
        $key = $match[1];
        if ($key === 'description') continue; // 已处理
        $value = trim($match[2]);
        
        // 去除引号
        if (preg_match('/^[\'"](.*)[\'"]$/', $value, $m)) {
            $value = $m[1];
        } elseif (preg_match('/^\[(.*)\]$/', $value, $m)) {
            $value = array_map('trim', explode(',', str_replace(["'", '"'], '', $m[1])));
        } elseif (strtolower($value) === 'true') {
            $value = true;
        } elseif (strtolower($value) === 'false') {
            $value = false;
        } elseif (is_numeric($value)) {
            $value = (float)$value;
        }
        
        $attrs[$key] = $value;
    }
    
    return $attrs;
}

/**
 * 从控制器源码提取 OpenAPI 基础注解
 */
function extractAnnotationsFromSource(string $source, string $controllerName): array {
    $operations = [];
    
    // 找到所有 #[OA\Method(...)] 注解
    $pattern = '/#\[OA\\\\(Get|Post|Put|Delete|Patch|Options|Head)\(/';
    preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    
    foreach ($matches as $match) {
        $method = strtolower($match[1][0]);
        $startPos = $match[0][1];
        
        // 找到完整的注解结束位置
        $result = extractBalanced($source, $startPos + strlen($match[0][0]) - 1);
        if (!$result) continue;
        
        $attrs = parseSimpleAttributes($result['content']);
        
        $operation = [
            'method' => $method,
            'path' => $attrs['path'] ?? '',
            'summary' => $attrs['summary'] ?? '',
            'description' => $attrs['description'] ?? '',
            'tags' => $attrs['tags'] ?? [],
            'parameters' => [],
            'requestBody' => null,
            'responses' => [],
            'security' => [[ 'requesttoken' => [] ]],
        ];
        
        // 解析 parameters（简化版）
        if (isset($attrs['parameters']) && is_string($attrs['parameters'])) {
            // 简单处理 parameters
            $paramPattern = '/new OA\\\\Parameter\([^)]*name:\s*[\'"]([^\'"]+)[\'"][^)]*in:\s*[\'"]([^\'"]+)[\'"]/';
            preg_match_all($paramPattern, $attrs['parameters'], $paramMatches, PREG_SET_ORDER);
            foreach ($paramMatches as $pm) {
                $operation['parameters'][] = [
                    'name' => $pm[1],
                    'in' => $pm[2],
                    'description' => '',
                    'required' => false,
                    'schema' => ['type' => 'string'],
                ];
            }
        }
        
        $operations[] = $operation;
    }
    
    return $operations;
}

/**
 * 获取手动定义的详细操作规范
 */
function getDetailedOperations(): array {
    return [
        // POST /api/report - 保存或提交周报
        'POST /api/v1/report' => [
            'description' => '保存周报草稿(submit=0)或正式提交周报(submit=1)，支持乐观锁并发控制',
            'requestBody' => [
                'description' => '周报数据',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['weekKey'],
                            'properties' => [
                                'weekKey' => ['type' => 'string', 'pattern' => '^\\d{4}-W\\d{2}$', 'example' => '2026-W49'],
                                'mood' => ['type' => 'string', 'enum' => ['顺利', '正常', '有风险', '受阻'], 'example' => '正常'],
                                'investAmount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000000, 'example' => 120],
                                'leaseCount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999, 'example' => 2],
                                'approveCount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999, 'example' => 1],
                                'visitCount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999, 'example' => 5],
                                'visitText' => ['type' => 'string', 'maxLength' => 65535, 'example' => '客户A: 沟通进展'],
                                'leaseText' => ['type' => 'string', 'maxLength' => 65535, 'example' => '项目A 起租 50万'],
                                'doneText' => ['type' => 'string', 'maxLength' => 65535, 'example' => '完成需求文档'],
                                'planText' => ['type' => 'string', 'maxLength' => 65535, 'example' => '下周拜访客户C'],
                                'riskText' => ['type' => 'string', 'maxLength' => 65535, 'example' => '项目B 逾期风险'],
                                'needText' => ['type' => 'string', 'maxLength' => 65535, 'example' => '需要法务支持'],
                                'nextLeaseCount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 999, 'example' => 1],
                                'nextLeaseAmount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10000000, 'example' => 50],
                                'nextLeaseText' => ['type' => 'string', 'maxLength' => 65535, 'example' => '项目C 预计下周起租'],
                                'submit' => ['type' => 'integer', 'enum' => [0, 1], 'example' => 0],
                                'expectedAt' => ['type' => 'integer', 'minimum' => 0, 'example' => 1703000000],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => [
                    'description' => '保存/提交成功',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok' => ['type' => 'boolean', 'example' => true],
                                    'report' => ['$ref' => '#/components/schemas/Report'],
                                    'lock' => ['type' => 'object'],
                                    'updatedAt' => ['type' => 'integer', 'example' => 1703000001],
                                ],
                            ],
                        ],
                    ],
                ],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '409' => ['description' => '并发冲突，请刷新后重试'],
                '429' => ['description' => '请求过于频繁'],
            ],
        ],
        
        // GET /api/reports - 获取当前用户的历史周报列表
        'GET /api/v1/reports' => [
            'responses' => [
                '200' => [
                    'description' => '成功返回周报列表',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'reports' => [
                                        'type' => 'array',
                                        'items' => ['$ref' => '#/components/schemas/Report'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '未找到'],
                '500' => ['description' => '服务器错误'],
            ],
        ],
        
        // GET /api/team - 获取团队周报统计
        'GET /api/v1/team' => [
            'parameters' => [
                ['name' => 'weekKey', 'in' => 'query', 'description' => '周次，默认本周', 'required' => false, 'schema' => ['type' => 'string', 'pattern' => '^\\d{4}-W\\d{2}$']],
            ],
            'responses' => [
                '200' => [
                    'description' => '成功返回团队统计',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'weekKey' => ['type' => 'string'],
                                    'weekLabel' => ['type' => 'string'],
                                    'members' => ['type' => 'array', 'items' => ['type' => 'object']],
                                    'summary' => ['type' => 'object'],
                                    'nav' => ['type' => 'object'],
                                ],
                            ],
                        ],
                    ],
                ],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '未找到'],
            ],
        ],
        
        // POST /api/report/return - 退回周报
        'POST /api/v1/report/return' => [
            'requestBody' => [
                'description' => '退回原因',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['uid', 'weekKey', 'reason'],
                            'properties' => [
                                'uid' => ['type' => 'string', 'example' => 'user123'],
                                'weekKey' => ['type' => 'string', 'pattern' => '^\\d{4}-W\\d{2}$', 'example' => '2026-W49'],
                                'reason' => ['type' => 'string', 'example' => '数据有误，请修正'],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => ['description' => '退回成功'],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '周报不存在'],
            ],
        ],
        
        // POST /api/report/lock - 锁定周报
        'POST /api/v1/report/lock' => [
            'requestBody' => [
                'description' => '锁定周报参数',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['uid', 'weekKey'],
                            'properties' => [
                                'uid' => ['type' => 'string', 'example' => 'user123'],
                                'weekKey' => ['type' => 'string', 'pattern' => '^\\d{4}-W\\d{2}$', 'example' => '2026-W49'],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => ['description' => '锁定成功'],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '周报不存在'],
            ],
        ],
        
        // POST /api/report/delete - 删除周报
        'POST /api/v1/report/delete' => [
            'requestBody' => [
                'description' => '删除周报参数',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['uid', 'weekKey'],
                            'properties' => [
                                'uid' => ['type' => 'string', 'example' => 'user123'],
                                'weekKey' => ['type' => 'string', 'pattern' => '^\\d{4}-W\\d{2}$', 'example' => '2026-W49'],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => ['description' => '删除成功'],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '周报不存在'],
            ],
        ],
        
        // GET /api/report/deleted - 已删除周报列表
        'GET /api/v1/report/deleted' => [
            'responses' => [
                '200' => [
                    'description' => '成功返回已删除周报列表',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'reports' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Report']],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
            ],
        ],
        
        // POST /api/report/restore - 恢复周报
        'POST /api/v1/report/restore' => [
            'requestBody' => [
                'description' => '恢复周报参数',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['id'],
                            'properties' => [
                                'id' => ['type' => 'integer', 'example' => 1],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => ['description' => '恢复成功'],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '周报不存在'],
            ],
        ],
        
        // POST /api/report/hard-delete - 永久删除周报
        'POST /api/v1/report/hard-delete' => [
            'requestBody' => [
                'description' => '永久删除周报参数',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['uid', 'weekKey'],
                            'properties' => [
                                'uid' => ['type' => 'string', 'example' => 'user123'],
                                'weekKey' => ['type' => 'string', 'pattern' => '^\\d{4}-W\\d{2}$', 'example' => '2026-W49'],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => ['description' => '永久删除成功'],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '周报不存在'],
            ],
        ],
        
        // POST /api/project - 新建或更新项目
        'POST /api/v1/project' => [
            'requestBody' => [
                'description' => '项目数据',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['name'],
                            'properties' => [
                                'id' => ['type' => 'integer', 'example' => 0],
                                'name' => ['type' => 'string', 'example' => '项目A'],
                                'description' => ['type' => 'string', 'example' => '项目描述'],
                                'status' => ['type' => 'string', 'enum' => ['planning', 'active', 'paused', 'done'], 'example' => 'active'],
                                'startDate' => ['type' => 'string', 'format' => 'date', 'example' => '2024-01-01'],
                                'dueDate' => ['type' => 'string', 'format' => 'date', 'example' => '2024-12-31'],
                                'clientName' => ['type' => 'string', 'example' => '客户A'],
                                'bizType' => ['type' => 'string', 'enum' => ['direct', 'saleback', 'operating', 'sublease'], 'example' => 'direct'],
                                'assetDesc' => ['type' => 'string', 'example' => '资产描述'],
                                'amount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000000, 'example' => 1000000],
                                'termMonths' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 600, 'example' => 12],
                                'rate' => ['type' => 'number', 'format' => 'float', 'minimum' => 0, 'maximum' => 100, 'example' => 5.5],
                                'stage' => ['type' => 'string', 'enum' => ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'], 'example' => 'initiate'],
                                'nextAction' => ['type' => 'string', 'example' => '跟进合同'],
                                'nextDate' => ['type' => 'string', 'format' => 'date', 'example' => '2024-02-01'],
                                'deptId' => ['type' => 'string', 'example' => 'dept_001'],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => [
                    'description' => '保存成功',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok' => ['type' => 'boolean', 'example' => true],
                                    'project' => ['$ref' => '#/components/schemas/Project'],
                                ],
                            ],
                        ],
                    ],
                ],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '项目不存在'],
                '422' => ['description' => '参数验证失败'],
            ],
        ],
        
        // DELETE /api/project/{id} - 删除项目
        'DELETE /api/v1/project/{id}' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'description' => '项目ID', 'required' => true, 'schema' => ['type' => 'integer']],
            ],
            'responses' => [
                '200' => [
                    'description' => '删除成功',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok' => ['type' => 'boolean', 'example' => true],
                                    'restorable' => ['type' => 'boolean', 'example' => true],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '项目不存在'],
            ],
        ],
        
        // GET /api/projects/deleted - 回收站项目列表
        'GET /api/v1/projects/deleted' => [
            'responses' => [
                '200' => [
                    'description' => '成功返回回收站项目列表',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'projects' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Project']],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
            ],
        ],
        
        // POST /api/project/{id}/restore - 恢复项目
        'POST /api/v1/project/{id}/restore' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'description' => '项目ID', 'required' => true, 'schema' => ['type' => 'integer']],
            ],
            'responses' => [
                '200' => [
                    'description' => '恢复成功',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok' => ['type' => 'boolean', 'example' => true],
                                    'project' => ['$ref' => '#/components/schemas/Project'],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '项目不存在'],
                '400' => ['description' => '项目未被删除'],
            ],
        ],
        
        // GET /api/project/{id}/audit - 项目审计日志
        'GET /api/v1/project/{id}/audit' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'description' => '项目ID', 'required' => true, 'schema' => ['type' => 'integer']],
            ],
            'responses' => [
                '200' => [
                    'description' => '成功返回审计日志',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'audit' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/AuditEntry']],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '项目不存在'],
            ],
        ],
        
        // GET /api/project/{id}/mentions - 项目被提及记录
        'GET /api/v1/project/{id}/mentions' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'description' => '项目ID', 'required' => true, 'schema' => ['type' => 'integer']],
            ],
            'responses' => [
                '200' => [
                    'description' => '成功返回提及记录',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'mentions' => ['type' => 'array', 'items' => ['type' => 'object']],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '项目不存在'],
            ],
        ],
        
        // POST /api/project/{id}/stage - 推进项目阶段
        'POST /api/v1/project/{id}/stage' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'description' => '项目ID', 'required' => true, 'schema' => ['type' => 'integer']],
                ['name' => 'stage', 'in' => 'query', 'description' => '目标阶段', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post']]],
                ['name' => 'note', 'in' => 'query', 'description' => '阶段变更原因', 'required' => false, 'schema' => ['type' => 'string']],
            ],
            'responses' => [
                '200' => [
                    'description' => '阶段推进成功',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok' => ['type' => 'boolean', 'example' => true],
                                    'project' => ['$ref' => '#/components/schemas/Project'],
                                ],
                            ],
                        ],
                    ],
                ],
                '400' => ['description' => '参数错误或阶段相同'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '项目不存在'],
            ],
        ],
        
        // GET /api/project/{id} - 获取项目详情
        'GET /api/v1/project/{id}' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'description' => '项目ID', 'required' => true, 'schema' => ['type' => 'integer']],
            ],
            'responses' => [
                '200' => [
                    'description' => '成功返回项目详情',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'project' => ['$ref' => '#/components/schemas/Project'],
                                    'tasks' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Task']],
                                    'members' => ['type' => 'array', 'items' => ['type' => 'object']],
                                    'canEdit' => ['type' => 'boolean'],
                                    'canDelete' => ['type' => 'boolean'],
                                    'canManage' => ['type' => 'boolean'],
                                    'audit' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/AuditEntry']],
                                    'timeline' => ['type' => 'array', 'items' => ['type' => 'object']],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '项目不存在'],
            ],
        ],
        
        // POST /api/task - 新建或更新任务
        'POST /api/v1/task' => [
            'requestBody' => [
                'description' => '任务数据',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['title', 'projectId'],
                            'properties' => [
                                'id' => ['type' => 'integer', 'example' => 0],
                                'projectId' => ['type' => 'integer', 'minimum' => 1, 'example' => 1],
                                'title' => ['type' => 'string', 'example' => '任务标题'],
                                'description' => ['type' => 'string', 'example' => '任务描述'],
                                'assigneeId' => ['type' => 'string', 'example' => 'user123'],
                                'status' => ['type' => 'string', 'enum' => ['todo', 'doing', 'done'], 'example' => 'todo'],
                                'priority' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 2, 'example' => 1],
                                'dueDate' => ['type' => 'string', 'format' => 'date', 'example' => '2024-12-31'],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => [
                    'description' => '保存成功',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok' => ['type' => 'boolean', 'example' => true],
                                    'task' => ['$ref' => '#/components/schemas/Task'],
                                ],
                            ],
                        ],
                    ],
                ],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '项目或任务不存在'],
            ],
        ],
        
        // POST /api/task/{id}/status - 修改任务状态
        'POST /api/v1/task/{id}/status' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'description' => '任务ID', 'required' => true, 'schema' => ['type' => 'integer']],
                ['name' => 'status', 'in' => 'query', 'description' => '目标状态', 'required' => false, 'schema' => ['type' => 'string', 'enum' => ['todo', 'doing', 'done']]],
            ],
            'responses' => [
                '200' => [
                    'description' => '状态更新成功',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok' => ['type' => 'boolean', 'example' => true],
                                    'task' => ['$ref' => '#/components/schemas/Task'],
                                ],
                            ],
                        ],
                    ],
                ],
                '400' => ['description' => '参数错误或状态无效'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '任务或项目不存在'],
            ],
        ],
        
        // DELETE /api/task/{id} - 删除任务
        'DELETE /api/v1/task/{id}' => [
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'description' => '任务ID', 'required' => true, 'schema' => ['type' => 'integer']],
            ],
            'responses' => [
                '200' => [
                    'description' => '删除成功',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'ok' => ['type' => 'boolean', 'example' => true],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '任务不存在'],
            ],
        ],
        
        // GET /api/org - 组织架构
        'GET /api/v1/org' => [
            'responses' => [
                '200' => [
                    'description' => '成功返回组织架构',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'orgChart' => ['type' => 'array', 'items' => ['type' => 'object']],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
            ],
        ],
        
        // GET /api/members - 成员列表
        'GET /api/v1/members' => [
            'responses' => [
                '200' => [
                    'description' => '成功返回成员列表',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'members' => ['type' => 'array', 'items' => ['type' => 'object']],
                                ],
                            ],
                        ],
                    ],
                ],
                '403' => ['description' => '权限不足'],
            ],
        ],
        
        // GET /api/settings - 获取设置
        'GET /api/v1/settings' => [
            'responses' => [
                '200' => ['description' => '成功返回设置'],
                '403' => ['description' => '权限不足'],
            ],
        ],
        
        // POST /api/settings - 保存设置
        'POST /api/v1/settings' => [
            'requestBody' => [
                'description' => '设置数据',
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'orgExcludeRoles' => ['type' => 'array', 'items' => ['type' => 'string']],
                                'excludeGroups' => ['type' => 'array', 'items' => ['type' => 'string']],
                                'reviewerGroups' => ['type' => 'array', 'items' => ['type' => 'string']],
                                'sentryDsn' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                '200' => ['description' => '保存成功'],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
            ],
        ],
        
        // GET /api/health - 公开健康检查
        'GET /api/v1/health' => [
            'responses' => [
                '200' => ['description' => '健康'],
                '503' => ['description' => '不健康'],
            ],
            'security' => [],
        ],
        
        // GET /api/ready - 就绪检查
        'GET /api/v1/ready' => [
            'responses' => [
                '200' => ['description' => '就绪'],
                '503' => ['description' => '未就绪'],
            ],
            'security' => [],
        ],
    ];
}

/**
 * 生成组件 Schema 定义
 */
function getComponentSchemas(): array {
    return [
        'Report' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'example' => 1],
                'userId' => ['type' => 'string', 'example' => 'user123'],
                'userName' => ['type' => 'string', 'example' => '张三'],
                'weekKey' => ['type' => 'string', 'format' => 'date-week', 'example' => '2024-W01'],
                'weekLabel' => ['type' => 'string', 'example' => '2024年第1周'],
                'mood' => ['type' => 'string', 'enum' => ['顺利', '正常', '有风险', '受阻'], 'example' => '正常'],
                'investAmount' => ['type' => 'integer', 'example' => 1000000],
                'leaseCount' => ['type' => 'integer', 'example' => 5],
                'approveCount' => ['type' => 'integer', 'example' => 3],
                'visitCount' => ['type' => 'integer', 'example' => 10],
                'nextLeaseCount' => ['type' => 'integer', 'example' => 2],
                'nextLeaseAmount' => ['type' => 'integer', 'example' => 500000],
                'visitText' => ['type' => 'string', 'example' => '拜访客户A...'],
                'leaseText' => ['type' => 'string', 'example' => '起租项目B...'],
                'doneText' => ['type' => 'string', 'example' => '完成合同签署...'],
                'planText' => ['type' => 'string', 'example' => '下周计划跟进...'],
                'riskText' => ['type' => 'string', 'example' => '项目C有延期风险...'],
                'needText' => ['type' => 'string', 'example' => '需要协调资源...'],
                'status' => ['type' => 'string', 'enum' => ['draft', 'submitted', 'returned', 'locked'], 'example' => 'submitted'],
                'lockedBy' => ['type' => 'string', 'nullable' => true, 'example' => 'manager1'],
                'lockedAt' => ['type' => 'integer', 'nullable' => true, 'example' => 1703000001],
                'createdAt' => ['type' => 'integer', 'example' => 1703000000],
                'updatedAt' => ['type' => 'integer', 'example' => 1703000001],
                'deletedAt' => ['type' => 'integer', 'nullable' => true, 'example' => 0],
            ],
        ],
        'Project' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'example' => 1],
                'name' => ['type' => 'string', 'example' => '项目A'],
                'description' => ['type' => 'string', 'example' => '项目描述'],
                'status' => ['type' => 'string', 'enum' => ['planning', 'active', 'paused', 'done'], 'example' => 'active'],
                'startDate' => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'example' => '2024-01-01'],
                'dueDate' => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'example' => '2024-12-31'],
                'clientName' => ['type' => 'string', 'nullable' => true, 'example' => '客户A'],
                'bizType' => ['type' => 'string', 'enum' => ['direct', 'saleback', 'operating', 'sublease'], 'example' => 'direct'],
                'assetDesc' => ['type' => 'string', 'nullable' => true, 'example' => '资产描述'],
                'amount' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100000000, 'example' => 1000000],
                'termMonths' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 600, 'example' => 12],
                'rate' => ['type' => 'number', 'format' => 'float', 'minimum' => 0, 'maximum' => 100, 'example' => 5.5],
                'stage' => ['type' => 'string', 'enum' => ['reserve', 'initiate', 'dd', 'risk', 'approve', 'sign', 'fund', 'post'], 'example' => 'initiate'],
                'nextAction' => ['type' => 'string', 'nullable' => true, 'example' => '跟进合同'],
                'nextDate' => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'example' => '2024-02-01'],
                'deptId' => ['type' => 'string', 'nullable' => true, 'example' => 'dept_001'],
                'ownerId' => ['type' => 'string', 'example' => 'user123'],
                'ownerName' => ['type' => 'string', 'example' => '张三'],
                'progress' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100, 'example' => 60],
                'taskTotal' => ['type' => 'integer', 'example' => 10],
                'taskDone' => ['type' => 'integer', 'example' => 6],
                'createdAt' => ['type' => 'integer', 'example' => 1703000000],
                'updatedAt' => ['type' => 'integer', 'example' => 1703000001],
                'deletedAt' => ['type' => 'integer', 'nullable' => true, 'example' => 0],
            ],
        ],
        'Task' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'example' => 1],
                'projectId' => ['type' => 'integer', 'example' => 1],
                'title' => ['type' => 'string', 'example' => '任务标题'],
                'description' => ['type' => 'string', 'example' => '任务描述'],
                'assigneeId' => ['type' => 'string', 'nullable' => true, 'example' => 'user123'],
                'assigneeName' => ['type' => 'string', 'nullable' => true, 'example' => '李四'],
                'status' => ['type' => 'string', 'enum' => ['todo', 'doing', 'done'], 'example' => 'todo'],
                'priority' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 2, 'example' => 1],
                'dueDate' => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'example' => '2024-12-31'],
                'createdAt' => ['type' => 'integer', 'example' => 1703000000],
                'updatedAt' => ['type' => 'integer', 'example' => 1703000001],
            ],
        ],
        'AuditEntry' => [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'example' => 1],
                'entity' => ['type' => 'string', 'example' => 'project'],
                'entityId' => ['type' => 'integer', 'example' => 1],
                'action' => ['type' => 'string', 'example' => 'create'],
                'detail' => ['type' => 'string', 'example' => '创建了项目：项目A'],
                'userId' => ['type' => 'string', 'example' => 'user123'],
                'userName' => ['type' => 'string', 'example' => '张三'],
                'createdAt' => ['type' => 'integer', 'example' => 1703000000],
            ],
        ],
        'ErrorResponse' => [
            'type' => 'object',
            'properties' => [
                'error' => ['type' => 'string', 'example' => 'bad-request'],
                'message' => ['type' => 'string', 'example' => '参数错误'],
            ],
        ],
        'SuccessResponse' => [
            'type' => 'object',
            'properties' => [
                'ok' => ['type' => 'boolean', 'example' => true],
            ],
        ],
    ];
}

/**
 * 构建完整的 OpenAPI 规范数组
 */
function buildOpenApiSpec(array $routes, array $operations): array {
    $detailedOps = getDetailedOperations();
    $paths = [];
    
    foreach ($routes as $route) {
        $path = $route['url'];
        $method = strtolower($route['verb']);
        $name = $route['name'];

        // 跳过向后兼容的 /api/ 别名，OpenAPI 仅文档化 /api/v1/ 路径
        if (str_starts_with($path, '/api/') && !str_starts_with($path, '/api/v1/')) {
            continue;
        }
        
        // 查找匹配的注解
        $annotation = null;
        foreach ($operations as $op) {
            if ($op['path'] === $path && $op['method'] === $method) {
                $annotation = $op;
                break;
            }
        }
        
        // 查找手动定义的详细规范
        $detailKey = strtoupper($method) . ' ' . $path;
        $detailed = $detailedOps[$detailKey] ?? null;
        
        if (!isset($paths[$path])) {
            $paths[$path] = [];
        }
        
        // 确定 responses：优先 detailed，其次 annotation，最后默认
        $responses = null;
        if ($detailed && isset($detailed['responses']) && !empty($detailed['responses'])) {
            $responses = $detailed['responses'];
        } elseif ($annotation && isset($annotation['responses']) && !empty($annotation['responses'])) {
            $responses = $annotation['responses'];
        }
        if (!$responses) {
            $responses = [
                '200' => ['description' => '成功'],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '未找到'],
                '500' => ['description' => '服务器错误'],
            ];
        }

        // 确定 security
        $security = $detailed['security'] ?? $annotation['security'] ?? [[ 'requesttoken' => [] ]];

        // 确定 requestBody
        $requestBody = $detailed['requestBody'] ?? $annotation['requestBody'] ?? null;

        if (!isset($paths[$path])) {
            $paths[$path] = [];
        }
        
        $paths[$path][$method] = [
            'summary' => $annotation['summary'] ?? ($detailed['summary'] ?? $name),
            'description' => $detailed['description'] ?? $annotation['description'] ?? '',
            'tags' => $annotation['tags'] ?? ($detailed['tags'] ?? ['未分类']),
            'parameters' => $detailed['parameters'] ?? $annotation['parameters'] ?? [],
            'responses' => $responses,
            'security' => $security,
        ];
        if ($requestBody) {
            $paths[$path][$method]['requestBody'] = $requestBody;
        }
    }
    
    return [
        'openapi' => '3.0.3',
        'info' => [
            'title' => '汇报应用 API',
            'version' => '1.35.3',
            'description' => 'Nextcloud 汇报应用的 REST API 文档',
            'contact' => [
                'name' => 'shangfangjian',
                'email' => 'shangfangjian@example.com',
            ],
        ],
        'servers' => [
            [
                'url' => '/apps/reports/api',
                'description' => '本地开发环境',
            ],
        ],
        'components' => [
            'securitySchemes' => [
                'requesttoken' => [
                    'type' => 'apiKey',
                    'in' => 'header',
                    'name' => 'requesttoken',
                    'description' => 'Nextcloud requesttoken (CSRF 保护)',
                ],
            ],
            'schemas' => getComponentSchemas(),
        ],
        'security' => [
            ['requesttoken' => []],
        ],
        'paths' => $paths,
    ];
}

/**
 * 将数组转换为 YAML 字符串
 */
function arrayToYaml(array $data, int $indent = 0): string {
    $yaml = '';
    $spaces = str_repeat(' ', $indent);
    
    foreach ($data as $key => $value) {
        if (is_array($value)) {
            if (empty($value)) {
                $yaml .= "$spaces$key: []\n";
            } else {
                $isList = isList($value);
                if ($isList) {
                    $yaml .= "$spaces$key:\n";
                    foreach ($value as $item) {
                        if (is_array($item)) {
                            $itemYaml = arrayToYaml($item, $indent + 2);
                            $itemYaml = preg_replace('/^' . str_repeat(' ', $indent + 2) . '/m', "$spaces  - ", $itemYaml);
                            $yaml .= $itemYaml;
                        } else {
                            $yaml .= "$spaces  - " . yamlEncode($item) . "\n";
                        }
                    }
                } else {
                    $yaml .= "$spaces$key:\n";
                    $yaml .= arrayToYaml($value, $indent + 2);
                }
            }
        } else {
            $yaml .= "$spaces$key: " . yamlEncode($value) . "\n";
        }
    }
    
    return $yaml;
}

function isList(array $array): bool {
    if (empty($array)) return false;
    $keys = array_keys($array);
    return $keys === range(0, count($array) - 1);
}

function yamlEncode($value): string {
    if ($value === null) return 'null';
    if ($value === true) return 'true';
    if ($value === false) return 'false';
    if (is_int($value) || is_float($value)) return (string)$value;
    $str = (string)$value;
    if (preg_match('/[\n\r\t:\[\]{},#&*!|>%@`]/', $str) || $str === '' || preg_match('/^[0-9]+$/', $str)) {
        return "'" . str_replace("'", "''", $str) . "'";
    }
    return $str;
}

// ============ 主程序 ============

$outputFile = $argv[1] ?? OUTPUT_FILE;

echo "正在生成 OpenAPI 规范...\n";

$routes = parseRoutes();
echo "解析路由: " . count($routes) . " 条\n";

$operations = scanControllers();
echo "扫描控制器: 找到 " . count($operations) . " 个带注解的操作\n";

$spec = buildOpenApiSpec($routes, $operations);

$yaml = arrayToYaml($spec);

file_put_contents($outputFile, $yaml);

echo "✅ OpenAPI 规范已生成: $outputFile\n";
echo "文件大小: " . round(filesize($outputFile) / 1024, 2) . " KB\n";
echo "API 路径数: " . count($spec['paths']) . "\n";
$opCount = 0;
foreach ($spec['paths'] as $path) {
    $opCount += count($path);
}
echo "操作数: $opCount\n";