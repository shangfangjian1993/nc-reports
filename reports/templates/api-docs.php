<?php
/**
 * API 文档页面模板 - Swagger UI
 *
 * @var array $_ 模板变量
 */

use OCP\Util;

Util::addStyle('reports', 'ui');

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>汇报应用 - REST API 文档</title>
	<link rel="stylesheet" href="<?php echo $_['baseUrl'] ?>/public/swagger-ui/swagger-ui.css">
	<style>
		body {
			margin: 0;
			padding: 0;
			background: #fafafa;
		}
		#swagger-ui {
			margin: 0;
			padding: 0;
			width: 100vw;
			height: 100vh;
			box-sizing: border-box;
		}
		.topbar {
			background-color: #1a1a1a !important;
		}
		.download-url-wrapper {
			display: none !important;
		}
	</style>
</head>
<body>
	<div id="swagger-ui"></div>
	<script src="<?php echo $_['baseUrl'] ?>/public/swagger-ui/swagger-ui-bundle.js"></script>
	<script src="<?php echo $_['baseUrl'] ?>/public/swagger-ui/swagger-ui-standalone-preset.js"></script>
	<script>
		window.onload = function() {
			const ui = SwaggerUIBundle({
				url: '<?php echo $_['baseUrl'] ?>/openapi.yaml',
				dom_id: '#swagger-ui',
				deepLinking: true,
				displayOperationId: true,
				displayRequestDuration: true,
				defaultModelsExpandDepth: 2,
				defaultModelExpandDepth: 2,
				defaultModelRendering: 'example',
				presets: [
					SwaggerUIBundle.presets.apis,
					SwaggerUIStandalonePreset
				],
				layout: 'StandaloneLayout',
				supportedSubmitMethods: ['get', 'post', 'put', 'delete', 'options'],
				validatorUrl: null,
				oauth2RedirectUrl: window.location.origin + '<?php echo $_['baseUrl'] ?>/oauth2-redirect.html',
			});
			window.ui = ui;
		};
	</script>
</body>
</html>
