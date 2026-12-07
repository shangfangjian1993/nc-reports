#!/usr/bin/env php
<?php
/**
 * OpenAPI Spec Generator
 * 
 * 从路由定义和控制器注解生成 OpenAPI 3.0 规范。
 * 用法: php scripts/generate-openapi.php [output-file]
 */

require_once __DIR__ . '/../vendor/autoload.php';

use OpenApi\Annotations as OA;
use OpenApi\Generator;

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
 * 扫描控制器目录，提取带有 OA 注解的类和方法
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
 * 从控制器源码提取 OpenAPI 注解
 */
function extractAnnotationsFromSource(string $source, string $controllerName): array {
    $operations = [];
    
    // 匹配完整的注解：#[OA\Method(...)]
    $pattern = "/#\[OA[^)]+\)/s";
    preg_match_all($pattern, $source, $matches, PREG_SET_ORDER);
    
    foreach ($matches as $match) {
        $fullMatch = $match[0];
        // 提取方法名：匹配 OA\Method
        if (preg_match('/OA\\\\(Get|Post|Put|Delete|Patch|Options|Head)/', $fullMatch, $m)) {
            $method = strtolower($m[1]);
        } else {
            continue;
        }
        
        // 解析属性
        $path = '';
        $summary = '';
        $description = '';
        $tags = [];
        $parameters = [];
        $requestBody = null;
        $responses = [];
        
        if (preg_match('/path:\s*[\'"]([^\'"]+)[\'"]/', $fullMatch, $m)) {
            $path = $m[1];
        }
        if (preg_match('/summary:\s*[\'"]([^\'"]+)[\'"]/', $fullMatch, $m)) {
            $summary = $m[1];
        }
        if (preg_match('/description:\s*[\'"]([^\'"]+)[\'"]/s', $fullMatch, $m)) {
            $description = $m[1];
        }
        if (preg_match('/tags:\s*\[([^\]]+)\]/', $fullMatch, $m)) {
            $tags = array_map('trim', explode(',', str_replace(["'", '"'], '', $m[1])));
        }
        // 解析 parameters
        if (preg_match('/parameters:\s*\[([^\]]+)\]/s', $fullMatch, $m)) {
            $paramsStr = $m[1];
            // 简化解析：提取每个 new OA\Parameter
            preg_match_all('/new OA\\\\Parameter\(([^)]+)\)/', $paramsStr, $paramMatches);
            foreach ($paramMatches[1] as $paramStr) {
                $param = [];
                if (preg_match('/name:\s*[\'"]([^\'"]+)[\'"]/', $paramStr, $pm)) $param['name'] = $pm[1];
                if (preg_match('/in:\s*[\'"]([^\'"]+)[\'"]/', $paramStr, $pm)) $param['in'] = $pm[1];
                if (preg_match('/description:\s*[\'"]([^\'"]+)[\'"]/', $paramStr, $pm)) $param['description'] = $pm[1];
                if (preg_match('/required:\s*(true|false)/', $paramStr, $pm)) $param['required'] = $pm[1] === 'true';
                if (preg_match('/schema:\s*new OA\\\\Schema\(([^)]+)\)/', $paramStr, $pm)) {
                    $schemaStr = $pm[1];
                    $schema = [];
                    if (preg_match('/type:\s*[\'"]([^\'"]+)[\'"]/', $schemaStr, $sm)) $schema['type'] = $sm[1];
                    if (preg_match('/format:\s*[\'"]([^\'"]+)[\'"]/', $schemaStr, $sm)) $schema['format'] = $sm[1];
                    if (preg_match('/enum:\s*\[([^\]]+)\]/', $schemaStr, $sm)) {
                        $schema['enum'] = array_map('trim', explode(',', str_replace(["'", '"'], '', $sm[1])));
                    }
                    if (preg_match('/minimum:\s*([\d.]+)/', $schemaStr, $sm)) $schema['minimum'] = (float)$sm[1];
                    if (preg_match('/maximum:\s*([\d.]+)/', $schemaStr, $sm)) $schema['maximum'] = (float)$sm[1];
                    if (preg_match('/example:\s*([^,)]+)/', $schemaStr, $sm)) $schema['example'] = trim($sm[1], " '\"");
                    $param['schema'] = $schema;
                }
                $parameters[] = $param;
            }
        }
        // 解析 requestBody
        if (preg_match('/requestBody:\s*new OA\\\\RequestBody\(([^)]+)\)/s', $fullMatch, $m)) {
            $rbStr = $m[1];
            $requestBody = [];
            if (preg_match('/required:\s*(true|false)/', $rbStr, $rm)) $requestBody['required'] = $rm[1] === 'true';
            if (preg_match('/content:\s*new OA\\\\MediaType\(([^)]+)\)/s', $rbStr, $rm)) {
                $contentStr = $rm[1];
                if (preg_match('/mediaType:\s*[\'"]([^\'"]+)[\'"]/', $contentStr, $cm)) {
                    $requestBody['content'][$cm[1]] = ['schema' => []];
                    if (preg_match('/schema:\s*new OA\\\\Schema\(([^)]+)\)/s', $contentStr, $cm)) {
                        $schemaStr = $cm[1];
                        $schema = [];
                        if (preg_match('/required:\s*\[([^\]]+)\]/', $schemaStr, $sm)) {
                            $schema['required'] = array_map('trim', explode(',', str_replace(["'", '"'], '', $sm[1])));
                        }
                        // 简化：只提取 properties 结构
                        $requestBody['content'][$cm[1]]['schema'] = ['type' => 'object']; // 简化
                    }
                }
            }
        }
        // 解析 responses
        if (preg_match('/responses:\s*\[([^\]]+)\]/s', $fullMatch, $m)) {
            $respStr = $m[1];
            preg_match_all('/new OA\\\\Response\(([^)]+)\)/s', $respStr, $respMatches);
            foreach ($respMatches[1] as $respStr) {
                $resp = [];
                if (preg_match('/response:\s*(\d+)/', $respStr, $rm)) $code = $rm[1];
                if (preg_match('/description:\s*[\'"]([^\'"]+)[\'"]/', $respStr, $rm)) $resp['description'] = $rm[1];
                if (preg_match('/content:\s*new OA\\\\JsonContent\(([^)]+)\)/s', $respStr, $rm)) {
                    $contentStr = $rm[1];
                    $resp['content'] = ['application/json' => ['schema' => ['type' => 'object']]];
                }
                if (isset($code)) {
                    $responses[$code] = $resp;
                }
            }
        }
        
        // 默认响应
        if (empty($responses)) {
            $responses = [
                '200' => ['description' => '成功'],
                '400' => ['description' => '参数错误'],
                '403' => ['description' => '权限不足'],
                '404' => ['description' => '未找到'],
                '500' => ['description' => '服务器错误'],
            ];
        }
        
        $operations[] = [
            'method' => $method,
            'path' => $path,
            'summary' => $summary,
            'description' => $description,
            'tags' => $tags,
            'parameters' => $parameters,
            'requestBody' => $requestBody,
            'responses' => $responses,
            'security' => [[ 'requesttoken' => [] ]],
        ];
    }
    
    return $operations;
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
    $paths = [];
    
    // 合并路由和注解信息
    foreach ($routes as $route) {
        $path = $route['url'];
        $method = strtolower($route['verb']);
        $name = $route['name'];
        
        // 查找匹配的注解
        $annotation = null;
        foreach ($operations as $op) {
            if ($op['path'] === $path && $op['method'] === $method) {
                $annotation = $op;
                break;
            }
        }
        
        if (!isset($paths[$path])) {
            $paths[$path] = [];
        }
        
        if ($annotation) {
            $paths[$path][$method] = [
                'summary' => $annotation['summary'] ?: $name,
                'description' => $annotation['description'] ?: '',
                'tags' => $annotation['tags'] ?: ['未分类'],
                'parameters' => $annotation['parameters'],
                'responses' => $annotation['responses'],
                'security' => $annotation['security'],
            ];
            if ($annotation['requestBody']) {
                $paths[$path][$method]['requestBody'] = $annotation['requestBody'];
            }
        } else {
            // 无注解的路由使用默认值
            $paths[$path][$method] = [
                'summary' => $name,
                'description' => '',
                'tags' => ['未分类'],
                'parameters' => [],
                'responses' => [
                    '200' => ['description' => '成功'],
                    '400' => ['description' => '参数错误'],
                    '403' => ['description' => '权限不足'],
                    '404' => ['description' => '未找到'],
                    '500' => ['description' => '服务器错误'],
                ],
                'security' => [[ 'requesttoken' => [] ]],
            ];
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
                            // 为列表项添加 - 前缀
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
    if (empty($array)) {
        return false;
    }
    $keys = array_keys($array);
    return $keys === range(0, count($array) - 1);
}

function yamlEncode($value): string {
    if ($value === null) {
        return 'null';
    }
    if ($value === true) {
        return 'true';
    }
    if ($value === false) {
        return 'false';
    }
    if (is_int($value) || is_float($value)) {
        return (string)$value;
    }
    // 字符串需要转义特殊字符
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