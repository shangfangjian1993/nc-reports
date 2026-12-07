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
 * 从控制器源码提取 OpenAPI 注解
 */
function extractAnnotationsFromSource(string $source): array {
    $operations = [];
    
    // 匹配完整的注解：#[OA\Method(...)]
    $pattern = "/#\[OA[^)]+\)/s";
    preg_match_all($pattern, $source, $matches, PREG_SET_ORDER);
    
    foreach ($matches as $match) {
        $fullMatch = $match[0];
        // 提取方法名：匹配 OA\Method
        if (preg_match('/OA[^\\(]+/', $fullMatch, $m)) {
            $methodPart = $m[0]; // 例如 "OA\\Get"
            $method = strtolower(substr($methodPart, 3)); // 去掉 "OA\\"
        } else {
            continue;
        }
        // 提取完整的属性字符串
        $attrStart = strpos($fullMatch, '(') + 1;
        $attrEnd = strrpos($fullMatch, ')');
        $attrs = substr($fullMatch, $attrStart, $attrEnd - $attrStart);
        
        // 解析属性
        $path = '';
        $summary = '';
        $description = '';
        $tags = [];
        
        if (preg_match('/path:\s*[\'"]([^'"]+)['"]/', $fullMatch, $m)) {
            $path = $m[1];
        }
        if (preg_match('/summary:\s*[\'"]([^'"]+)['"]/', $fullMatch, $m)) {
            $summary = $m[1];
        }
        if (preg_match('/description:\s*[\'"]([^'\'"]+)['"]/s', $fullMatch, $m)) {
            $description = $m[1];
        }
        if (preg_match('/tags:\s*\[([^\]]+)\]/', $fullMatch, $m)) {
            $tags = array_map('trim', explode(',', str_replace([''', '"'], '', $m[1])));
        }
        
        $operations[] = [
            'method' => $method,
            'path' => $path,
            'summary' => $summary,
            'description' => $description,
            'tags' => $tags,
            'parameters' => [],
            'requestBody' => null,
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
    
    return $operations;
}

