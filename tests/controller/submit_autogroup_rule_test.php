<?php
/**
*
* Auto Groups extension for the phpBB Forum Software package.
*
* @copyright (c) 2015 phpBB Limited <https://www.phpbb.com>
* @license GNU General Public License, version 2 (GPL-2.0)
*
*/

namespace phpbb\autogroups\tests\controller;

require_once __DIR__ . '/../../../../../includes/functions_acp.php';

class submit_autogroup_rule_test extends admin_controller_base
{
	/**
	 * Data set for test_submit_autogroup_rule
	 *
	 * @return array Array of test data
	 */
	public function submit_autogroup_rule_data()
	{
		return array(
			array(
				0, // test insert new data (without excluded groups)
				array(
					array('autogroups_type_id', 0, false, \phpbb\request\request_interface::REQUEST, 0),
					array('autogroups_min_value', 0, false, \phpbb\request\request_interface::REQUEST, 12),
					array('autogroups_max_value', 0, false, \phpbb\request\request_interface::REQUEST, 34),
					array('autogroups_group_id', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_default', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_notify', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_excluded_groups', [0], false, \phpbb\request\request_interface::REQUEST, []),
				),
				E_USER_NOTICE,
			),
			array(
				1, // test insert new data (with excluded groups)
				array(
					array('autogroups_type_id', 0, false, \phpbb\request\request_interface::REQUEST, 0),
					array('autogroups_min_value', 0, false, \phpbb\request\request_interface::REQUEST, 12),
					array('autogroups_max_value', 0, false, \phpbb\request\request_interface::REQUEST, 34),
					array('autogroups_group_id', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_default', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_notify', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_excluded_groups', [0], false, \phpbb\request\request_interface::REQUEST, [2, 3]),
				),
				E_USER_NOTICE,
			),
			array(
				2, // test update existing data (without excluded groups)
				array(
					array('autogroups_type_id', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_min_value', 0, false, \phpbb\request\request_interface::REQUEST, 56),
					array('autogroups_max_value', 0, false, \phpbb\request\request_interface::REQUEST, 78),
					array('autogroups_group_id', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_default', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_notify', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_excluded_groups', [0], false, \phpbb\request\request_interface::REQUEST, []),
				),
				E_USER_NOTICE,
			),
			array(
				3, // test update existing data (with excluded groups)
				array(
					array('autogroups_type_id', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_min_value', 0, false, \phpbb\request\request_interface::REQUEST, 56),
					array('autogroups_max_value', 0, false, \phpbb\request\request_interface::REQUEST, 78),
					array('autogroups_group_id', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_default', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_notify', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_excluded_groups', [0], false, \phpbb\request\request_interface::REQUEST, [2, 3]),
				),
				E_USER_NOTICE,
			),
			array(
				4, // test error: no group id
				array(
					array('autogroups_type_id', 0, false, \phpbb\request\request_interface::REQUEST, 2),
					array('autogroups_min_value', 0, false, \phpbb\request\request_interface::REQUEST, 56),
					array('autogroups_max_value', 0, false, \phpbb\request\request_interface::REQUEST, 78),
					array('autogroups_group_id', 0, false, \phpbb\request\request_interface::REQUEST, 0),
					array('autogroups_default', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_notify', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_excluded_groups', [0], false, \phpbb\request\request_interface::REQUEST, []),
				),
				E_USER_WARNING,
			),
			array(
			5, // test error: max = min values
				array(
					array('autogroups_type_id', 0, false, \phpbb\request\request_interface::REQUEST, 3),
					array('autogroups_min_value', 0, false, \phpbb\request\request_interface::REQUEST, 0),
					array('autogroups_max_value', 0, false, \phpbb\request\request_interface::REQUEST, 0),
					array('autogroups_group_id', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_default', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_notify', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_excluded_groups', [0], false, \phpbb\request\request_interface::REQUEST, []),
				),
				E_USER_WARNING,
			),
			array(
			6, // test error: group id in excluded group ids
				array(
					array('autogroups_type_id', 0, false, \phpbb\request\request_interface::REQUEST, 3),
					array('autogroups_min_value', 0, false, \phpbb\request\request_interface::REQUEST, 0),
					array('autogroups_max_value', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_group_id', 0, false, \phpbb\request\request_interface::REQUEST, 1),
					array('autogroups_default', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_notify', false, false, \phpbb\request\request_interface::REQUEST, true),
					array('autogroups_excluded_groups', [0], false, \phpbb\request\request_interface::REQUEST, [1, 2]),
				),
				E_USER_WARNING,
			),
		);
	}

	/**
	 * Test the save_autogroup_rule() method when submitting data
	 * Data is submitted by the submit_autogroup_rule() method
	 *
	 * @dataProvider submit_autogroup_rule_data
	 */
	public function test_submit_autogroup_rule($id, $requestMap, $errNo)
	{
		global $config, $request;

		$config = new \phpbb\config\config(array('form_token_lifetime' => 3600));
		$request = $this->request;
		$creation_time = time() - 1;
		$requestMap[] = array('creation_time', 0, false, \phpbb\request\request_interface::REQUEST, $creation_time);
		$requestMap[] = array('form_token', '', false, \phpbb\request\request_interface::REQUEST, hash_hmac('sha256', $creation_time . '|phpbb_autogroups_rule|', $this->user->data['user_form_salt']));

		// Assert the admin_controller is instantiated
		self::assertInstanceOf('\phpbb\autogroups\controller\admin_controller', $this->admin_controller);

		// Return true from is_set_post()
		$this->request->expects(self::exactly(3))
			->method('is_set_post')
			->willReturn(true);

		// Get the requested variable data
		$this->request->expects(self::atLeastOnce())
			->method('variable')
			->willReturnMap($requestMap);

		// Check that the expected trigger_error() is called
		$this->setExpectedTriggerError($errNo);

		// Call the save_autogroup_rule() method
		$this->admin_controller->save_autogroup_rule($id);
	}

	public function invalid_form_key_data()
	{
		return array(
			'missing on add' => array(0, ''),
			'invalid on edit' => array(1, 'invalid-token'),
		);
	}

	/**
	 * @dataProvider invalid_form_key_data
	 */
	public function test_rejects_invalid_form_key($id, $token)
	{
		global $config, $request;

		$config = new \phpbb\config\config(array('form_token_lifetime' => 3600));
		$request = $this->request;
		$request->method('is_set_post')->willReturnMap(array(
			array('submit', true),
			array('creation_time', $token !== ''),
			array('form_token', $token !== ''),
		));
		$request->method('variable')->willReturnMap(array(
			array('creation_time', 0, false, \phpbb\request\request_interface::REQUEST, time() - 1),
			array('form_token', '', false, \phpbb\request\request_interface::REQUEST, $token),
		));
		$this->manager->expects(self::never())->method('sync_autogroups');

		$this->setExpectedTriggerError(E_USER_WARNING, $this->user->lang('FORM_INVALID'));
		$this->admin_controller->save_autogroup_rule($id);
	}
}
