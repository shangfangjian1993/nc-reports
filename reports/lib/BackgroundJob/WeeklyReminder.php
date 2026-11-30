<?php

declare(strict_types=1);

namespace OCA\MsflReport\BackgroundJob;

use DateTime;
use DateTimeZone;
use OCA\MsflReport\AppInfo\Application;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Service\Role;
use OCA\MsflReport\Service\Settings;
use OCA\MsflReport\Service\Week;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\Notification\IManager as INotificationManager;

/**
 * 每周五 15:30 之后，给当周还没提交汇报的 staff 成员发一条通知
 * 每 30 分钟检查一次，同一周只发一次
 */
class WeeklyReminder extends TimedJob {

	private const TZ = 'Asia/Shanghai';

	public function __construct(
		ITimeFactory $time,
		private ReportMapper $reportMapper,
		private IGroupManager $groupManager,
		private INotificationManager $notificationManager,
		private IConfig $config,
	) {
		parent::__construct($time);
		$this->setInterval(1800);
	}

	protected function run($argument): void {
		$now = new DateTime('now', new DateTimeZone(self::TZ));

		// 只在周五 15:30 - 18:00 之间提醒
		if ((int)$now->format('N') !== 5) {
			return;
		}
		$minutes = ((int)$now->format('G')) * 60 + (int)$now->format('i');
		if ($minutes < 15 * 60 + 30 || $minutes > 18 * 60) {
			return;
		}

		$week = Week::current();
		$last = (string)$this->config->getAppValue(Application::APP_ID, 'last_reminder_week', '');
		if ($last === $week) {
			return;
		}

		$members = [];
		foreach (Settings::staffGroups() as $groupName) {
			$group = $this->groupManager->get($groupName);
			if ($group === null) {
				continue;
			}
			foreach ($group->getUsers() as $user) {
				$uid = $user->getUID();
				// 信审组不参与汇报；系统管理员不需要填周报
				if (Role::isExcluded($this->groupManager->getUserGroupIds($user)) || $this->groupManager->isAdmin($uid)) {
					continue;
				}
				$members[$uid] = $user;
			}
		}
		if ($members === []) {
			return;
		}

		$submitted = $this->reportMapper->userIdsByWeek($week);
		$sent = 0;
		foreach ($members as $uid => $user) {
			if (in_array($uid, $submitted, true)) {
				continue;
			}
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setDateTime(new DateTime('now', new DateTimeZone(self::TZ)))
				->setObject('report', $week)
				->setSubject('weekly_reminder', ['week' => Week::label($week)])
				->setUser($uid);
			$this->notificationManager->notify($notification);
			$sent++;
		}

		$this->config->setAppValue(Application::APP_ID, 'last_reminder_week', $week);
		$this->config->setAppValue(Application::APP_ID, 'last_reminder_count', (string)$sent);
	}
}
