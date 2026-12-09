#!/bin/bash
# 把本地仓库接到 GitHub：加 origin、推 main、说明后续保护设置。
#
# 用法：
#   scripts/setup-github.sh git@github.com:<用户名>/<仓库>.git
#   scripts/setup-github.sh https://github.com/<用户名>/<仓库>.git
#
# 前提：仓库已在 GitHub 上创建（空仓库），且本机有推送凭据：
#   SSH：公钥已加到 GitHub（Settings → SSH and GPG keys）
#   HTTPS：已配置 PAT（credential helper 或 URL 里带 token）
set -euo pipefail

URL="${1:-}"
if [ -z "$URL" ]; then
	echo "用法: scripts/setup-github.sh <仓库地址>" >&2
	exit 1
fi

cd "$(dirname "$0")/.."

if git remote get-url origin >/dev/null 2>&1; then
	echo "origin 已存在：$(git remote get-url origin)"
	echo "要改地址：git remote set-url origin $URL"
else
	git remote add origin "$URL"
	echo "已添加 origin → $URL"
fi

echo
echo "== 检查连通性 =="
if ! git ls-remote --exit-code origin >/dev/null 2>&1; then
	echo "推送不了：检查仓库是否存在、凭据是否配好。" >&2
	echo "  SSH： ssh -T git@github.com   （应返回 Hi <用户名>!）" >&2
	echo "  HTTPS：确认 PAT 有 repo 权限" >&2
	exit 1
fi
echo "ok"

echo
echo "== 推送 main =="
git push -u origin main

echo
echo "已完成。GitHub 上还需要手动设置（一次性）："
echo "  1. Settings → Branches → 保护 main：要求 PR + CI 通过"
echo "  2. Settings → Actions → 允许 workflow 运行"
echo "  3. 可选：开启 Dependabot alerts、Secret scanning"
