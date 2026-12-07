#!/usr/bin/env php
<?php
/**
 * OpenAPI → TypeScript API Client 生成器
 * 
 * 从 reports/openapi.yaml 生成 TypeScript API 客户端。
 * 用法: php scripts/generate-api-client.php [openapi.yaml] [output.ts]
 */

require_once __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Yaml\Yaml;

const SPEC_FILE = __DIR__ . '/../reports/openapi.yaml';
const OUTPUT_FILE = __DIR__ . '/../src/api/generated-client.ts';

/**
 * 将 OpenAPI 类型映射为 TypeScript 类型
 */
function openApiTypeToTs(string $type, array $schema = []): string {
    switch ($type) {
        case 'integer': return 'number';
        case 'number': return 'number';
        case 'boolean': return 'boolean';
        case 'string': {
            if (isset($schema['enum']) && is_array($schema['enum'])) {
                return "'" . implode("' | '", $schema['enum']) . "'";
            }
            if (isset($schema['format'])) {
                return match ($schema['format']) {
                    'date' => 'string',
                    'date-time' => 'string',
                    'date-week' => 'string',
                    'float' => 'number',
                    'int64' => 'number',
                    default => 'string',
                };
            }
            return 'string';
        }
        case 'array': {
            $items = $schema['items'] ?? ['type' => 'string'];
            $itemType = is_array($items) && isset($items['type'])
                ? openApiTypeToTs($items['type'], $items)
                : 'any';
            return $itemType . '[]';
        }
        case 'object': return 'Record<string, any>';
        default: return 'any';
    }
}

/**
 * 解析 $ref 引用
 */
function resolveRef(string $ref, array $schemas): ?array {
    if (!str_starts_with($ref, '#/components/schemas/')) {
        return null;
    }
    $name = substr($ref, strlen('#/components/schemas/'));
    return $schemas[$name] ?? null;
}

/**
 * 生成 TypeScript 接口定义
 */
function generateSchemas(array $schemas): string {
    $lines = [];
    $lines[] = '/** 自动生成，请勿手动修改 */';
    $lines[] = '';
    
    foreach ($schemas as $name => $schema) {
        $type = $schema['type'] ?? 'object';
        $properties = $schema['properties'] ?? [];
        $required = $schema['required'] ?? [];
        
        $lines[] = "export interface {$name} {";
        
        foreach ($properties as $propName => $propSchema) {
            $isRequired = in_array($propName, $required, true);
            $propType = isset($propSchema['\$ref'])
                ? substr($propSchema['\$ref'], strlen('#/components/schemas/'))
                : openApiTypeToTs($propSchema['type'] ?? 'string', $propSchema);
            
            $optional = $isRequired ? '' : '?';
            $description = $propSchema['description'] ?? '';
            if ($description) {
                $lines[] = "    /** {$description} */";
            }
            $example = $propSchema['example'] ?? null;
            if ($example !== null) {
                $lines[] = "    /** @example " . json_encode($example) . " */";
            }
            $lines[] = "    {$propName}{$optional}: {$propType};";
            $lines[] = '';
        }
        
        $lines[] = '}';
        $lines[] = '';
    }
    
    return implode("\n", $lines);
}

/**
 * 生成 API 方法
 */
function generateApiMethods(array $paths): string {
    $lines = [];
    $lines[] = '/** API 方法 - 自动生成，请勿手动修改 */';
    $lines[] = '';
    $lines[] = 'import { api, apiGet, apiPost, apiDelete } from "./client";';
    $lines[] = '';
    
    foreach ($paths as $path => $ops) {
        // 仅生成 API 路由（/api/v1/ 前缀），跳过页面路由
        if (!str_starts_with($path, '/api/v1/')) {
            continue;
        }
        
        foreach ($ops as $method => $op) {
            $summary = $op['summary'] ?? $op['description'] ?? '';
            $parameters = $op['parameters'] ?? [];
            $requestBody = $op['requestBody'] ?? null;
            $responses = $op['responses'] ?? [];
            
            // 响应类型
            $responseType = 'any';
            if (isset($responses['200']['content']['application/json']['schema'])) {
                $schema = $responses['200']['content']['application/json']['schema'];
                if (isset($schema['\$ref'])) {
                    $responseType = substr($schema['\$ref'], strlen('#/components/schemas/'));
                } elseif (isset($schema['type']) && $schema['type'] === 'array') {
                    $items = $schema['items'] ?? [];
                    if (isset($items['\$ref'])) {
                        $responseType = substr($items['\$ref'], strlen('#/components/schemas/')) . '[]';
                    }
                }
            }
            
            // 提取路径模板中的参数（如 {id}）
            preg_match_all('/\{(\w+)\}/', $path, $pathParamMatches);
            $pathParams = $pathParamMatches[1] ?? [];
            
            // 路径参数替换为模板字符串
            $tsPath = preg_replace('/\{(\w+)\}/', '${$1}', $path);
            
            // 构建参数列表：先路径参数，再查询参数，最后 body
            $params = [];
            $bodyParam = null;
            
            // 路径参数（必填）
            foreach ($pathParams as $pName) {
                $params[] = "{$pName}: string";
            }
            
            // 查询参数（来自 OA 注解），去重
            $seenParamNames = [];
            foreach ($parameters as $param) {
                if (($param['in'] ?? '') !== 'query') {
                    continue;
                }
                $paramName = $param['name'] ?? 'param';
                if (in_array($paramName, $seenParamNames, true)) {
                    continue;
                }
                $seenParamNames[] = $paramName;
                $paramType = 'string';
                if (isset($param['schema']['type'])) {
                    $paramType = openApiTypeToTs($param['schema']['type'], $param['schema']);
                }
                $required = $param['required'] ?? false;
                $params[] = "{$paramName}?: {$paramType}";
            }
            
            if ($requestBody) {
                $bodyType = 'any';
                $content = $requestBody['content'] ?? [];
                if (isset($content['application/json']['schema'])) {
                    $schema = $content['application/json']['schema'];
                    if (isset($schema['\$ref'])) {
                        $bodyType = substr($schema['\$ref'], strlen('#/components/schemas/'));
                    } else {
                        $bodyType = 'Record<string, any>';
                    }
                }
                $required = $requestBody['required'] ?? false;
                $params[] = "body: {$bodyType}" . (!$required ? '?' : '');
                $bodyParam = 'body';
            }
            
            $paramList = $params ? implode(', ', $params) : '';
            
            // 生成方法名
            $methodName = generateMethodName($op, $method, $path);
            
            $lines[] = "/** {$summary} */";
            $lines[] = "export function {$methodName}({$paramList}): Promise<{$responseType}> {";
            
            // 构建调用参数
            // 路径参数已在模板字符串中处理
            // 查询参数作为对象传递给 apiGet/apiPost/apiDelete
            $queryParams = array_filter($parameters, fn($p) => ($p['in'] ?? '') === 'query');
            $queryParamNames = [];
            foreach ($queryParams as $p) {
                $pn = $p['name'] ?? 'param';
                if (!in_array($pn, $queryParamNames, true)) {
                    $queryParamNames[] = $pn;
                }
            }
            
            switch ($method) {
                case 'get':
                    if ($queryParamNames) {
                        $lines[] = "    return apiGet<{$responseType}>('{$tsPath}', { " . implode(', ', $queryParamNames) . " });";
                    } else {
                        $lines[] = "    return apiGet<{$responseType}>('{$tsPath}');";
                    }
                    break;
                case 'post':
                    if ($bodyParam) {
                        if ($queryParamNames) {
                            $lines[] = "    return apiPost<{$responseType}>('{$tsPath}', body, { " . implode(', ', $queryParamNames) . " });";
                        } else {
                            $lines[] = "    return apiPost<{$responseType}>('{$tsPath}', body);";
                        }
                    } else {
                        if ($queryParamNames) {
                            $lines[] = "    return apiPost<{$responseType}>('{$tsPath}', undefined, { " . implode(', ', $queryParamNames) . " });";
                        } else {
                            $lines[] = "    return apiPost<{$responseType}>('{$tsPath}', undefined);";
                        }
                    }
                    break;
                case 'delete':
                    if ($queryParamNames) {
                        $lines[] = "    return apiDelete<{$responseType}>('{$tsPath}', { " . implode(', ', $queryParamNames) . " });";
                    } else {
                        $lines[] = "    return apiDelete<{$responseType}>('{$tsPath}');";
                    }
                    break;
                default:
                    $lines[] = "    return api<{$responseType}>('{$tsPath}', { method: '{$method}' });";
                    break;
            }
            
            $lines[] = '}';
            $lines[] = '';
        }
    }
    
    return implode("\n", $lines);
}

/**
 * 生成方法名
 */
function generateMethodName(array $op, string $httpMethod, string $path): string {
    $summary = $op['summary'] ?? '';
    if ($summary) {
        // 从 summary 生成 camelCase 方法名
        $name = preg_replace('/[^a-zA-Z0-9]/', ' ', $summary);
        $name = str_replace(' ', '', ucwords($name));
        $name = lcfirst($name);
        if ($name) {
            return $name;
        }
    }
    
    // 从路径和方法生成
    $pathParts = explode('/', trim($path, '/'));
    $parts = [];
    foreach ($pathParts as $part) {
        if (str_starts_with($part, '{')) {
            $parts[] = 'By' . ucfirst(substr($part, 1, -1));
        } else {
            $parts[] = ucfirst($part);
        }
    }
    $name = lcfirst($httpMethod . implode('', $parts));
    return $name ?: 'apiCall';
}

// ============ 主程序 ============

$specFile = $argv[1] ?? SPEC_FILE;
$outputFile = $argv[2] ?? OUTPUT_FILE;

if (!file_exists($specFile)) {
    fwrite(STDERR, "错误: 规范文件不存在: {$specFile}\n");
    exit(1);
}

echo "正在生成 TypeScript API 客户端...\n";
echo "规范文件: {$specFile}\n";

$spec = Yaml::parseFile($specFile);
$paths = $spec['paths'] ?? [];
$schemas = $spec['components']['schemas'] ?? [];

$tsCode = [];
$tsCode[] = '/**';
$tsCode[] = ' * 自动生成的 TypeScript API 客户端';
$tsCode[] = ' * 来源: reports/openapi.yaml';
$tsCode[] = ' * 生成时间: ' . date('Y-m-d H:i:s');
$tsCode[] = ' * 请勿手动修改，请重新运行 scripts/generate-api-client.php';
$tsCode[] = ' */';
$tsCode[] = '';
$tsCode[] = generateSchemas($schemas);
$tsCode[] = generateApiMethods($paths);

file_put_contents($outputFile, implode("\n", $tsCode));

echo "✅ TypeScript API 客户端已生成: {$outputFile}\n";
echo "Schema 数量: " . count($schemas) . "\n";
$opCount = 0;
foreach ($paths as $ops) {
    if (is_array($ops)) {
        $opCount += count($ops);
    }
}
echo "API 方法数量: {$opCount}\n";
