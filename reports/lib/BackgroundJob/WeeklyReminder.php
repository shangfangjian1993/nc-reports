<?php

declare(strict_types=1);

namespace OCA\MsflReport\BackgroundJob;

use DateTime;
use DateTimeZone;
use OCA\MsflReport\AppInfo\Application;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Service\NotificationPrefs;
use OCA\MsflReport\Service\ReportDuty;
use OCA\MsflReport\Service\Week;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use OCP\Notification\IManager as INotificationManager;

/**
 * 每周五 15:30 之后，给当周还没提交汇报、且需要写周报的人发一条通知
 * （1.32.1 起只有客户经理、业务主管需要写，口径见 Role::mustReport / ReportDuty::dueUsers）。
 * 每 30 分钟检查一次，同一周只发一次
 */
class WeeklyReminder extends TimedJob {

	private const TZ = 'Asia/Shanghai';

	public function __construct(
		ITimeFactory $time,
		private ReportMapper $reportMapper,
		private ReportDuty $duty,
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

		$sent = $this->remind($week);
		if ($sent < 0) {
			return;
		}

		$this->config->setAppValue(Application::APP_ID, 'last_reminder_week', $week);
		$this->config->setAppValue(Application::APP_ID, 'last_reminder_count', (string)$sent);
	}

	/**
	 * 给 $week 还没交周报、且需要写周报的人各发一条通知。返回发出的条数；
	 * 没有任何需要汇报的人时返回 -1（不记「本周已提醒」，下次再看）。
	 */
	public function remind(string $week): int {
		$members = $this->duty->dueUsers();
		if ($members === []) {
			return -1;
		}
		// 只存了草稿的人也要催：已交只认 ReportLock::isHandedIn（1.32.2）
		$submitted = array_fill_keys(ReportDuty::handedInUids($this->reportMapper->findByWeek($week)), true);
		$sent = 0;
		foreach ($members as $uid => $user) {
			if (isset($submitted[$uid])) {
				continue;
			}
			// 用户关掉了这类通知就不发
			if (!NotificationPrefs::wants($this->config, (string)$uid, NotificationPrefs::WEEKLY)) {
				continue;
			}
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(Application::APP_ID)
				->setDateTime(new DateTime('now', new DateTimeZone(self::TZ)))
				->setObject('report', $week)
				->setSubject('weekly_reminder', ['week' => Week::label($week)])
				->setUser((string)$uid);
			$this->notificationManager->notify($notification);
			$sent++;
		}
		return $sent;
	}
}
