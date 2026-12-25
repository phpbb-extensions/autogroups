<?php
/**
 *
 * Auto Groups extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2026 phpBB Limited <https://www.phpbb.com>
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace phpbb\autogroups\tests\controller;

class submit_autogroups_options_test extends admin_controller_base
{
	protected function tearDown(): void
	{
		unset($_POST['cancel']);
		parent::tearDown();
	}

	public function test_submit_autogroups_options_preserves_groups_on_cancel()
	{
		global $request;

		$_POST['cancel'] = true;
		$request = $this->request;
		$this->request->method('is_set_post')->with('cancel')->willReturn(true);
		$this->request->expects(self::once())
			->method('variable')
			->with('group_ids', array(0))
			->willReturn(array(1));

		$this->admin_controller->submit_autogroups_options();

		self::assertSame(array(2), $this->get_exempt_group_ids());
	}

	public static function exemption_data()
	{
		return array(
			'regular groups' => array(USER_NORMAL, array(), array(1), array(1)),
			'protected group submitted' => array(USER_NORMAL, array(1), array(1, 2), array(2)),
			'protected group omitted' => array(USER_NORMAL, array(2), array(1), array(1, 2)),
			'empty selection' => array(USER_NORMAL, array(2), array(), array(2)),
			'founder changes protected groups' => array(USER_FOUNDER, array(1, 2), array(1), array(1)),
		);
	}

	/**
	 * @dataProvider exemption_data
	 */
	public function test_submit_autogroups_options_updates_selected_groups($user_type, $protected_ids, $selected_ids, $expected_ids)
	{
		global $config, $db, $language, $phpbb_root_path, $phpEx, $request, $user;

		$this->db->sql_query('UPDATE ' . GROUPS_TABLE . '
			SET group_founder_manage = 1
			WHERE ' . $this->db->sql_in_set('group_id', $protected_ids, false, true));
		$config = new \phpbb\config\config(array('form_token_lifetime' => 3600));
		$db = $this->createMock(\phpbb\db\driver\driver_interface::class);
		$db->expects(self::once())->method('sql_query');
		$db->method('sql_affectedrows')->willReturn(1);
		$request = $this->request;
		$language = new \phpbb\language\language(new \phpbb\language\language_file_loader($phpbb_root_path, $phpEx));
		$user->data['user_type'] = $user_type;
		$user->session_id = 'session-id';
		$user->data['user_last_confirm_key'] = 'confirm-key';

		$confirm_time = time();
		$values = array(
			'group_ids' => $selected_ids,
			'confirm' => $language->lang('YES'),
			'confirm_uid' => 2,
			'sess' => 'session-id',
			'confirm_key' => 'confirm-key',
			'confirm_time' => $confirm_time,
			'confirm_token' => hash_hmac('sha256', '2|session-id||' . $confirm_time, 'confirm-key'),
		);
		$this->request->method('variable')->willReturnCallback(function ($name, $default) use ($values) {
			return array_key_exists($name, $values) ? $values[$name] : $default;
		});

		$this->admin_controller->submit_autogroups_options();

		self::assertSame($expected_ids, $this->get_exempt_group_ids());
	}

	public function test_get_excluded_groups_returns_selected_names()
	{
		$method = new \ReflectionMethod($this->admin_controller, 'get_excluded_groups');
		$method->setAccessible(true);

		self::assertSame(array(1 => 'GROUP1'), $method->invoke($this->admin_controller, '[1]'));
	}

	private function get_exempt_group_ids()
	{
		$sql = 'SELECT group_id
			FROM ' . GROUPS_TABLE . '
			WHERE autogroup_default_exempt = 1
			ORDER BY group_id';
		$result = $this->db->sql_query($sql);
		$group_ids = array_map('intval', array_column($this->db->sql_fetchrowset($result), 'group_id'));
		$this->db->sql_freeresult($result);

		return $group_ids;
	}
}
