# 常用任务快捷方式。全部在飞牛 NAS 的仓库目录里执行。
# 复杂参数见 CONTRIBUTING.md。

STAGING_DIR ?= /vol1/1000/shangfangjian/ncr-staging
PORT ?= 8895
ROLE ?= gm

.DEFAULT_GOAL := help
.PHONY: help build typecheck test sanity regress permcheck deploy deploy-dry rollback verify all

help: ## 列出所有目标
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | awk -F':.*## ' '{printf "  \033[36m%-14s\033[0m %s\n", $$1, $$2}'

build: ## 前端构建
	npm run build

typecheck: ## TypeScript 类型检查
	npm run typecheck

test: ## PHPUnit + php -l + 设计令牌
	bash scripts/test.sh

sanity: ## 静态自检（路由、短类名、双层初始化…）
	STAGING_DIR=$(STAGING_DIR) bash scripts/sanity.sh

regress: ## 宽度回归（默认 gm，ROLE=am 可切）
	PORT=$(PORT) bash preview/regress.sh $(ROLE)

permcheck: ## 权限回归（16 账号 × 全部路由，需要 staging）
	bash scripts/permcheck.sh

deploy-dry: ## 部署演练（只读，不改生产）
	bash scripts/deploy.sh --dry-run

deploy: ## 部署到生产
	bash scripts/deploy.sh

rollback: ## 回滚（需 STAMP=备份时间戳）
	@test -n "$(STAMP)" || (echo "用法: make rollback STAMP=20261208123456" && false)
	bash scripts/deploy.sh --rollback $(STAMP)

verify: ## 部署后验证（17 项）
	bash scripts/verify.sh

all: test sanity regress ## 本地门禁（部署前跑这个）
