<?php
/**
 * 自定义 500 错误页（生产 debug=false 时使用）。
 * 放在 reports/templates/500.php，Nextcloud 会自动加载应用模板目录下的 500.php。
 * 不包含任何堆栈、敏感信息，仅友好提示 + 错误 ID（供管理员查日志关联）。
 */

// 从 $_SERVER 或异常上下文取 requestId（若有）
$requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? $_SERVER['REQUEST_ID'] ?? bin2hex(random_bytes(6));
$appName = '汇报';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title>服务器错误 &ndash; <?php p($appName); ?></title>
	<style>
		:root {
			--nc-bg: #f5f6f7;
			--nc-card: #fff;
			--nc-text: #222;
			--nc-muted: #6b6b6b;
			--nc-primary: #00679e;
			--nc-primary-hover: #00557f;
			--nc-line: #e4e4e4;
			--nc-radius: 8px;
		}
		@media (prefers-color-scheme: dark) {
			:root {
				--nc-bg: #1e1e1e;
				--nc-card: #2a2a2a;
				--nc-text: #eee;
				--nc-muted: #999;
				--nc-primary: #4da8da;
				--nc-primary-hover: #6db5e5;
				--nc-line: #3a3a3a;
			}
		}
		* { box-sizing: border-box; }
		body {
			margin: 0; min-height: 100vh;
			font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, "Noto Sans SC", sans-serif;
			background: var(--nc-bg);
			color: var(--nc-text);
			display: flex; align-items: center; justify-content: center;
			padding: 24px;
		}
		.card {
			width: 100%; max-width: 420px;
			background: var(--nc-card);
			border: 1px solid var(--nc-line);
			border-radius: var(--nc-radius);
			padding: 40px 32px;
			text-align: center;
			box-shadow: 0 4px 24px rgba(0,0,0,.08);
		}
		.icon { font-size: 56px; line-height: 1; margin-bottom: 16px; color: var(--nc-primary); }
		h1 { margin: 0 0 8px; font-size: 22px; font-weight: 600; }
		p { margin: 0 0 16px; color: var(--nc-muted); font-size: 15px; line-height: 1.6; }
		.code {
			display: inline-block;
			margin: 12px 0 24px;
			padding: 8px 16px;
			background: var(--nc-bg);
			border: 1px solid var(--nc-line);
			border-radius: 6px;
			font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
			font-size: 13px;
			color: var(--nc-muted);
			word-break: break-all;
		}
		.btn {
			display: inline-block;
			padding: 10px 24px;
			background: var(--nc-primary);
			color: #fff;
			border: none;
			border-radius: 6px;
			font-size: 14px; font-weight: 500;
			cursor: pointer;
			text-decoration: none;
			transition: background .15s;
		}
		.btn:hover { background: var(--nc-primary-hover); }
		.footer { margin-top: 28px; padding-top: 16px; border-top: 1px solid var(--nc-line); font-size: 12px; color: var(--nc-muted); }
	</style>
</head>
<body>
	<div class="card">
		<div class="icon" aria-hidden="true">⚠</div>
		<h1>服务器暂时不可用</h1>
		<p>很抱歉，<?php p($appName); ?> 遇到了一个内部错误。我们已经记录了详细信息，技术人员会尽快处理。</p>
		<div class="code">错误 ID：<?php p($requestId); ?></div>
		<p>您可以：</p>
		<a class="btn" href="#" onclick="location.reload(); return false;">刷新重试</a>
		&nbsp;&nbsp;
		<a class="btn" style="background:var(--nc-muted)" href="<?php p(\OCP\Util::linkToRoute('page#index')); ?>">返回首页</a>
		<div class="footer">
			如问题持续，请联系管理员并提供上方错误 ID。<br>
			<?php p($appName); ?> &middot; Nextcloud
		</div>
	</div>
</body>
</html>