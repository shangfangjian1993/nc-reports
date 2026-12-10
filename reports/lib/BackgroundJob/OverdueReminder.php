<?php

declare(strict_types=1);

namespace OCA\MsflReport\BackgroundJob;

use DateTime;
use DateTimeZone;
use OCA\MsflReport\AppInfo\Application;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Service\NotificationPrefs;
use OCA\MsflReport\Service\Week;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use OCP\Notification\IManager as INotificationManager;

/**
 * 每周一上午 9:00–12:00，给「项目的下一步动作已经逾期」的负责人发一条通知。
 *
 * 为什么是周一：周五填周报时已经能看到逾期面板，周一上班再提醒一次，
 * 让人第一时间处理上周没做完的事。同一周只发一次。
 *
 * 只提醒负责人（ownerId）自己，不抄送领导——领导在概览的「待办与逾期」面板里能看到全辖。
 */
class OverdueReminder extends TimedJob {

	private const TZ = 'Asia/Shanghai';

	public function __construct(
		ITimeFactory $time,
		private ProjectMapper $projectMapper,
		private INotificationManager $notificationManager,
		private IConfig $config,
	) {
		parent::__construct($time);
		$this->setInterval(1800);
	}

	protected function run($argument): void {
		$now = new DateTime('now', new DateTimeZone(self::TZ));

		// 只在周一 9:00 - 12:00 之间提醒
		if ((int)$now->format('N') !== 1) {
			return;
		}
		$minutes = ((int)$now->format('G')) * 60 + (int)$now->format('i');
		if ($minutes < 9 * 60 || $minutes > 12 * 60) {
			return;
		}

		$week = Week::current();
		$last = (string)$this->config->getAppValue(Application::APP_ID, 'last_overdue_week', '');
		if ($last === $week) {
			return;
		}

		$sent = $this->remind();
		$this->config->setAppValue(Application::APP_ID, 'last_overdue_week', $week);
		$this->config->setAppValue(Application::APP_ID, 'last_overdue_count', (string)$sent);
	}

	/**
	 * 给每个有逾期动作的负责人发一条通知（每人一条，列出项目数）。返回发出的人次。
	 */
	public function remind(): int {
		$byOwner = [];
		foreach ($this->projectMapper->findOverdue(Week::today()) as $p) {
			$owner = (string)$p->getOwnerId();
			if ($owner === '') {
				continue;
			}
			$byOwner[$owner][] = $p;
		}
		$sent = 0;
		foreach ($byOwner as $uid => $projects) {
			// 用户关掉了这类通知就不发
			if (!NotificationPrefs::wants($this->config, (string)$uid, NotificationPrefs::OVERDUE)) {
				continue;
			}
			$names = array_slice(array_map(static fn ($p): string => (string)$p->getName(), $projects), 0, 3);
			$more = count($projects) > 3 ? ' 等 ' . count($projects) . ' 个' : '';
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setDateTime(new DateTime('now', new DateTimeZone(self::TZ)))
				->setObject('project_overdue', Week::today())
				->setSubject('overdue_actions', ['count' => (string)count($projects), 'names' => implode('、', $names) . $more])
				->setUser((string)$uid);
			$this->notificationManager->notify($notification);
			$sent++;
		}
		return $sent;
	}
}
