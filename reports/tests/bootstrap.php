<?php

declare(strict_types=1);

/**
 * 测试引导。两种模式：
 *
 * A. 独立模式（默认，scripts/test.sh 用的就是它）：环境变量 MSFL_VENDOR 指向装了
 *    phpunit + nextcloud/ocp 的 vendor/。不需要 Nextcloud 实例、不连任何数据库：
 *    OCP\Server::get() 实际调用 \OC::$server->get()，这里补一个只能 get/set 的
 *    替身容器（tests/Support），IConfig 由 BaseTestCase 注入内存版。
 *    —— 测试不再在生产容器里跑，也不会改到任何真实的 appconfig。
 *
 * B. Nextcloud 模式：设 NC_ROOT（Nextcloud 根目录，比如 staging 容器里的 /var/www/html）
 *    时引导真实的 Nextcloud。只在需要真实环境排查时用，别对生产用。
 *
 * 两种模式都先注册自己的 autoloader，把 OCA\MsflReport\* 指向
 * 「当前这份代码」，而不是已部署的那份。这样测的才是准备部署的代码。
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

// 2) 独立模式：vendor 的 autoload + \OC::$server 替身；Nextcloud 模式：引导真实的 Nextcloud
$ncRoot = (string)getenv('NC_ROOT');
$vendor = (string)getenv('MSFL_VENDOR');
$standalone = $ncRoot === '';
define('MSFL_TEST_STANDALONE', $standalone);

if ($standalone) {
	$autoload = ($vendor !== '' ? $vendor : dirname(__DIR__, 2) . '/vendor') . '/autoload.php';
	if (!is_file($autoload)) {
		fwrite(STDERR, "找不到 {$autoload}\n"
			. "独立模式要设 MSFL_VENDOR 指向装了 phpunit + nextcloud/ocp 的 vendor/（scripts/test.sh 会自动设）；\n"
			. "或设 NC_ROOT 指向 Nextcloud 根目录走 Nextcloud 模式。\n");
		exit(1);
	}
	require_once $autoload;
	// nextcloud/ocp 包没有 autoload 段：OCP / NCU 命名空间自己映射一次（vendor 里有映射也无妨）
	$ocpDir = dirname($autoload) . '/nextcloud/ocp';
	spl_autoload_register(static function (string $class) use ($ocpDir): void {
		foreach (['OCP\\', 'NCU\\'] as $ns) {
			if (str_starts_with($class, $ns)) {
				$file = $ocpDir . '/' . str_replace('\\', '/', $class) . '.php';
				if (is_file($file)) {
					require_once $file;
				}
				return;
			}
		}
	});
	require_once __DIR__ . '/Support/FakeServer.php';
	if (!class_exists('OC', false)) {
		require_once __DIR__ . '/Support/OC.php';
	}
	\OC::$server = new \OCA\MsflReport\Tests\Support\FakeServer();
} else {
	$base = $ncRoot . '/lib/base.php';
	if (!is_file($base)) {
		fwrite(STDERR, "找不到 Nextcloud：{$base}\n"
			. "请设置环境变量 NC_ROOT 指向 Nextcloud 目录。\n");
		exit(1);
	}
	require_once $base;
}

// 2b) base.php / vendor autoload 加载后又 prepend 一次，确保我们的 autoloader 排在官方前面
spl_autoload_register($appAutoloader, true, true);
spl_autoload_register($testAutoloader, true, true);

// 2c) Db 目录：实体继承 OCP 的基类，得等 base.php（或 vendor autoload）加载完。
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

// 3) Nextcloud 模式下应用必须已安装（appconfig 里的组织配置存在）
if ($standalone) {
	return;
}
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
