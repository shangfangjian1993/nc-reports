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

// 1) 先接管本应用的类加载（注册在 Nextcloud 的 autoloader 之前，它就不会抢）
spl_autoload_register(static function (string $class): void {
	$prefix = 'OCA\\MsflReport\\';
	if (!str_starts_with($class, $prefix)) {
		return;
	}
	$rel = str_replace('\\', '/', substr($class, strlen($prefix)));
	$file = dirname(__DIR__) . '/lib/' . $rel . '.php';
	if (is_file($file)) {
		require_once $file;
	}
});

// 1b) 测试类之间也要能互相引用（BaseTestCase 等）
spl_autoload_register(static function (string $class): void {
	$prefix = 'OCA\\MsflReport\\Tests\\';
	if (!str_starts_with($class, $prefix)) {
		return;
	}
	$rel = str_replace('\\', '/', substr($class, strlen($prefix)));
	$file = __DIR__ . '/' . $rel . '.php';
	if (is_file($file)) {
		require_once $file;
	}
});

// 2) 再引导 Nextcloud（拿 IConfig、IAppManager 这些服务）
$ncRoot = getenv('NC_ROOT') ?: '/var/www/html';
$base = $ncRoot . '/lib/base.php';

if (!is_file($base)) {
	fwrite(STDERR, "找不到 Nextcloud：{$base}\n"
		. "请设置环境变量 NC_ROOT 指向 Nextcloud 目录。\n");
	exit(1);
}

require_once $base;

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
