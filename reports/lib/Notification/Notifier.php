<?php

declare(strict_types=1);

namespace OCA\MsflReport\Notification;

use OCA\MsflReport\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier {

	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return '周报与项目';
	}

	/**
	 * @return string[]
	 */
	public function getNotificationTypes(): array {
		return [\OCP\Notification\IManager::TYPE_INFO];
	}

	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}

		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);

		$params = $notification->getSubjectParameters();

		if ($notification->getSubject() === 'overdue_actions') {
			$count = (string)($params['count'] ?? '0');
			$names = (string)($params['names'] ?? '');
			$notification->setRichSubject($l->t('有 {count} 个项目的下一步动作已逾期', ['count' => $count]), ['count' => $count]);
			$notification->setParsedSubject($l->t('有 %s 个项目的下一步动作已逾期', [$count]));
			if ($names !== '') {
				$notification->setRichMessage($l->t('{names}', ['names' => $names]), ['names' => $names]);
				$notification->setParsedMessage($names);
			}
			$notification->setLink($this->urlGenerator->linkToRouteAbsolute('reports.page.overview'));
			return $notification;
		}

		if ($notification->getSubject() !== 'weekly_reminder') {
			throw new AlreadyProcessedException();
		}

		$week = (string)($params['week'] ?? '');

		$notification->setRichSubject($l->t('本周工作汇报待提交'), []);
		$notification->setParsedSubject($l->t('本周工作汇报待提交'));
		$notification->setRichMessage(
			$l->t('{week} 的汇报还没有提交，请在周五 17:00 前完成填写。', ['week' => $week]),
			['week' => ['type' => 'highlight', 'id' => $week, 'name' => $week]]
		);
		$notification->setParsedMessage(
			$l->t('%s 的汇报还没有提交，请在周五 17:00 前完成填写。', [$week])
		);
		$notification->setLink($this->urlGenerator->linkToRouteAbsolute('reports.page.report'));

		return $notification;
	}
}
