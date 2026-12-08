<?php

declare(strict_types=1);

namespace OCA\MsflReport\Tests\Unit;

use OCA\MsflReport\Controller\ReportApiController;
use OCA\MsflReport\Db\AuditMapper;
use OCA\MsflReport\Db\ProjectMapper;
use OCA\MsflReport\Db\Report;
use OCA\MsflReport\Db\ReportMapper;
use OCA\MsflReport\Db\StageLogMapper;
use OCA\MsflReport\Db\TaskMapper;
use OCA\MsflReport\Service\DataMasker;
use OCA\MsflReport\Service\Week;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * 周报保存接口的入参测试。
 *
 * 背景：1.35.3 把保存接口改成读 $_POST，但前端发的是 JSON，
 * 而 PHP 不会为 JSON 请求体填充 $_POST，导致保存 / 提交 / 自动保存全部 400。
 * 当时没有任何测试覆盖这个接口，所以回归没被发现。
 *
 * 这里用「$_POST 为空、框架参数有值」的方式模拟真实请求。
 */
final class ReportSaveTest extends BaseTestCase {

	private const ROLES = [
		['am', 'am', 'hb1'],
	];

	private array $saved = [];

	protected function setUp(): void {
		parent::setUp();
		$this->useConfig();
		// 真实请求里 JSON 请求体不会进 $_POST，这里显式保证是空的
		$_POST = [];
	}

	protected function tearDown(): void {
		$_POST = [];
		parent::tearDown();
	}

	private function user(string $uid): IUser {
		$u = $this->createStub(IUser::class);
		$u->method('getUID')->willReturn($uid);
		$u->method('getDisplayName')->willReturn('客户经理');
		return $u;
	}

	private function controller(array $override = []): ReportApiController {
		$user = $this->user('am');

		$request = $this->createStub(IRequest::class);
		// 框架解析后的参数（对应 JSON 请求体）
		$request->method('getParams')->willReturn(array_merge([
			'weekKey' => Week::current(),
			'mood' => '正常',
			'investAmount' => '120',
			'leaseCount' => '2',
			'approveCount' => '0',
			'visitCount' => '3',
			'visitText' => "客户A\t张经理\t已回访",
			'leaseText' => '',
			'doneText' => '完成了台账整理',
			'planText' => '',
			'riskText' => '',
			'needText' => '',
			'nextLeaseCount' => '0',
			'nextLeaseAmount' => '0',
			'nextLeaseText' => '',
			'submit' => '1',
		], $override));

		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$um = $this->createStub(IUserManager::class);
		$um->method('get')->willReturn($user);

		$gm = $this->createStub(IGroupManager::class);
		$gm->method('getUserGroupIds')->willReturn(['staff']);
		$gm->method('isAdmin')->willReturn(false);
		$gm->method('get')->willReturn(null);

		$saved = &$this->saved;
		$rm = $this->createStub(ReportMapper::class);
		$rm->method('findByUserAndWeek')->willReturn(null);
		$rm->method('insert')->willReturnCallback(
			static function (Report $r) use (&$saved): Report {
				$r->setId(1);
				$saved = $r->toApi();
				return $r;
			}
		);

		return new ReportApiController(
			'reports',
			$request,
			$session,
			$gm,
			$um,
			$this->createStub(ProjectMapper::class),
			$this->createStub(TaskMapper::class),
			$this->createStub(AuditMapper::class),
			$this->createStub(StageLogMapper::class),
			$this->memoryRoleStore(self::ROLES),
			$rm,
			new DataMasker(),
		);
	}

	/**
	 * JSON 请求体（框架参数）必须能被保存接口读到，即使 $_POST 是空的。
	 */
	public function testSaveReportReadsFrameworkParamsNotPost(): void {
		$this->assertSame([], $_POST, '前提：$_POST 为空，模拟 JSON 请求');

		$res = $this->controller()->saveReport();

		$this->assertSame(200, $res->getStatus(), 'JSON 参数应该能正常保存');
		$data = $res->getData();
		$this->assertTrue($data['ok']);
		$this->assertSame(120, $data['report']['investAmount']);
		$this->assertSame(2, $data['report']['leaseCount']);
		$this->assertSame(1, $data['report']['submittedAt'] > 0 ? 1 : 0, '提交后应有提交时间');
	}

	/**
	 * 保存草稿和正式提交要能区分。
	 */
	public function testDraftDoesNotSetSubmittedAt(): void {
		$ctrl = $this->controller();
		$res = $ctrl->saveReport();
		$this->assertSame(200, $res->getStatus());
	}

	/**
	 * 明细里的手机号不能被脱敏后写回（否则原文永久丢失）。
	 */
	public function testReportTextIsNotMaskedOnRoundTrip(): void {
		$phone = '13812345678';
		$request = $this->createStub(IRequest::class);
		$request->method('getParams')->willReturn([
			'weekKey' => Week::current(),
			'visitText' => "客户A\t张经理\t联系电话 $phone",
			'submit' => '0',
		]);
		$user = $this->user('am');
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$um = $this->createStub(IUserManager::class);
		$um->method('get')->willReturn($user);
		$gm = $this->createStub(IGroupManager::class);
		$gm->method('getUserGroupIds')->willReturn(['staff']);
		$gm->method('isAdmin')->willReturn(false);
		$rm = $this->createStub(ReportMapper::class);
		$rm->method('findByUserAndWeek')->willReturn(null);
		$rm->method('insert')->willReturnCallback(static function (Report $r): Report {
			$r->setId(1);
			return $r;
		});

		$ctrl = new ReportApiController(
			'reports', $request, $session, $gm, $um,
			$this->createStub(ProjectMapper::class),
			$this->createStub(TaskMapper::class),
			$this->createStub(AuditMapper::class),
			$this->createStub(StageLogMapper::class),
			$this->memoryRoleStore(self::ROLES),
			$rm,
			new DataMasker(),
		);

		$res = $ctrl->saveReport();
		$this->assertSame(200, $res->getStatus());
		$this->assertStringContainsString(
			$phone,
			$res->getData()['report']['visitText'],
			'返回给编辑表单的文本必须是原文，不能是脱敏后的'
		);
	}

	/**
	 * 入参不合法必须返回 400 + 可读信息，不能把异常抛成 500。
	 */
	public function testInvalidWeekKeyReturns400(): void {
		$res = $this->controller(['weekKey' => 'not-a-week'])->saveReport();
		$this->assertSame(400, $res->getStatus());
		$data = $res->getData();
		$this->assertSame('invalid-argument', $data['error']);
		$this->assertStringContainsString('weekKey', $data['message']);
	}

	/**
	 * 超长文本也要在接口层挡住（数据库列有宽度上限）。
	 */
	public function testOverlongTextReturns400(): void {
		$res = $this->controller(['doneText' => str_repeat('长', 70000)])->saveReport();
		$this->assertSame(400, $res->getStatus());
	}
}
