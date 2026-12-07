/** 应用内 URL。OC 由 Nextcloud 页面注入（main.php）。 */

declare const OC: { generateUrl(path: string): string };

export function url(path: string): string {
	return OC.generateUrl('/apps/reports' + path);
}
