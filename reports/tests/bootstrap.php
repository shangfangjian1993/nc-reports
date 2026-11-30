<?php

declare(strict_types=1);

/**
 * 测试引导。
 *
 * 这些测试只测纯逻辑（角色识别、权限判定、部门匹配），
 * 但要用到 Nextcloud 的服务容器拿配置，所以引导真实的 Nextcloud。
 *
 * 关键：先注册自己的 autoloader，把 OCA\MsflReport\* 指向
 * 「当前这份代码」（测试时被同步到容器 /tmp 下的副本），
 * 而不是已部署的那份。这样测的才是准备部署的代码。
 *
 * NC_ROOT 可以用环境变量覆盖，默认 /var/www/html。
 */

// 1) 接管本应用的类加载。
//
// 必须 prepend（插到队首）：Nextcloud 的 base.php 里已经注册了官方 autoloader，
// 它把 OCA\MsflReport\* 指向**已部署**的 /var/www/html/custom_apps/reports/lib。
// 如果我们的 autoloader 排在它后面，先命中的是官方那个，
// 测试就变成在测线上代码 —— 没部署的新方法会报「未定义」。
//
// $prepend = true 让它排在前面；require base.php 之后再 prepend 一次，
// 因为 base.php 加载过程中可能又注册了新的 autoloader。
$appAutoloader = static function (string $class): void {
	$prefix = 'OCA\\MsflReport\\';
	if (!str_starts_with($class, $prefix)) {
		return;
	}
	$rel = str_replace('\\', '/', substr($class, strlen($prefix)));
	$file = dirname(__DIR__) . '/lib/' . $rel . '.php';
	if (is_file($file)) {
		require_once $file;
	}
};

// 1b) 测试类之间也要能互相引用（BaseTestCase 等）
$testAutoloader = static function (string $class): void {
	$prefix = 'OCA\\MsflReport\\Tests\\';
	if (!str_starts_with($class, $prefix)) {
		return;
	}
	$rel = str_replace('\\', '/', substr($class, strlen($prefix)));
	$file = __DIR__ . '/' . $rel . '.php';
	if (is_file($file)) {
		require_once $file;
	}
};

spl_autoload_register($appAutoloader, true, true);
spl_autoload_register($testAutoloader, true, true);

// 1c) 显式加载测试副本里的 Service 类。
//
// 必须在 require base.php 之前：Nextcloud 对已安装 app 用 classmap 加载，
// 绕过 spl_autoload_register 的顺序。一旦类已经定义，classmap 就不会再 require
// 线上那份 —— 于是测的确实是「准备部署的这份」。
//
// 只加载 Service：Db 里的实体继承 OCP\AppFramework\Db\Entity，
// 那要等 base.php 之后才可用（见 2c）。
$libDir = dirname(__DIR__) . '/lib';
foreach (glob($libDir . '/Service/*.php') ?: [] as $file) {
	require_once $file;
}

// 2) 再引导 Nextcloud（拿 IConfig、IAppManager 这些服务）
$ncRoot = getenv('NC_ROOT') ?: '/var/www/html';
$base = $ncRoot . '/lib/base.php';

if (!is_file($base)) {
	fwrite(STDERR, "找不到 Nextcloud：{$base}\n"
		. "请设置环境变量 NC_ROOT 指向 Nextcloud 目录。\n");
	exit(1);
}

require_once $base;

// 2b) base.php 加载后又 prepend 一次，确保我们的 autoloader 排在官方前面
spl_autoload_register($appAutoloader, true, true);
spl_autoload_register($testAutoloader, true, true);

// 2c) Db 目录：实体继承 OCP 的基类，得等 base.php 加载完。
// 同样显式 require，抢在 classmap 之前。
foreach (glob($libDir . '/Db/*.php') ?: [] as $file) {
	require_once $file;
}

// 2d) 自检：确认应用类是从「测试副本」加载的，不是从线上部署的那份。
//
// 这一步很关键：如果加载错了，测试会悄悄地在测线上代码，
// 「改了没部署的代码」测不出来，看起来全绿其实什么也没测到。
$probe = 'OCA\\MsflReport\\Service\\Membership';
$rc = new ReflectionClass($probe);
$loadedFrom = (string)$rc->getFileName();
$expectDir = realpath(dirname(__DIR__) . '/lib/Service');
$actualDir = realpath(dirname($loadedFrom));
if ($actualDir !== $expectDir) {
	fwrite(STDERR, "加载的类来自 " . $loadedFrom . "\n"
		. "期望来自 " . $expectDir . "/\n"
		. "——测试在测线上部署的那份，不是准备部署的这份。\n");
	exit(1);
}

// 3) 应用必须已安装（appconfig 里的组织配置存在）
$manager = \OCP\Server::get(\OCP\App\IAppManager::class);
$installed = false;
foreach ($manager->getInstalledApps() as $id) {
	if ($id === 'reports') {
		$installed = true;
		break;
	}
}
if (!$installed) {
	fwrite(STDERR, "reports 应用没装好。\n");
	exit(1);
}
