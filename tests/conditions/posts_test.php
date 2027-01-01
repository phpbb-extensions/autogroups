<?php
/**
*
* Auto Groups extension for the phpBB Forum Software package.
*
* @copyright (c) 2014 phpBB Limited <https://www.phpbb.com>
* @license GNU General Public License, version 2 (GPL-2.0)
*
*/

namespace phpbb\autogroups\tests\conditions;

/**
 * Run tests on the posts type class.
 */
class posts_test extends type_test_case
{
	protected $condition_type = 'phpbb.autogroups.type.posts';

	public function get_condition()
	{
		return new \phpbb\autogroups\conditions\type\posts(
			$this->phpbb_container,
			$this->db,
			$this->lang,
			'phpbb_autogroups_rules',
			'phpbb_autogroups_types',
			$this->root_path,
			$this->php_ext
		);
	}

	private function get_manager()
	{
		$this->phpbb_container->set($this->condition_type, $this->get_condition());
		return new \phpbb\autogroups\conditions\manager(
			array(),
			$this->phpbb_container,
			$this->phpbb_container->get('cache.driver'),
			$this->db,
			$this->lang,
			'phpbb_autogroups_rules',
			'phpbb_autogroups_types'
		);
	}

	public function test_sync_updates_only_the_selected_rule()
	{
		$this->helper_update_user_data(1, 10);
		$this->helper_update_user_data(2, 10);
		$this->helper_update_user_data(3, 100);

		$this->get_manager()->sync_autogroups(1);

		$groups = $this->helper->get_users_groups(array(1, 3));
		self::assertContains(2, array_map('intval', $groups[1]));
		self::assertNotContains(3, array_map('intval', $groups[3]));
	}

	/**
	 * Cover users with and without eligible membership-days data.
	 *
	 * @return array User types and whether the membership-days rule protects the user
	 */
	public static function overlapping_membership_rule_cases()
	{
		return array(
			'active member qualifies by membership days' => array(USER_NORMAL, true),
			'inactive member is excluded by membership rule' => array(USER_INACTIVE, false),
		);
	}

	/**
	 * An eligible membership-days rule can preserve membership during a post-count resync.
	 *
	 * @dataProvider overlapping_membership_rule_cases
	 * @param int $user_type phpBB user type
	 * @param bool $remains_in_group Whether the user should retain group membership
	 * @return void
	 */
	public function test_resync_posts_with_overlapping_membership_rule($user_type, $remains_in_group)
	{
		$membership = new \phpbb\autogroups\conditions\type\membership(
			$this->phpbb_container,
			$this->db,
			$this->lang,
			'phpbb_autogroups_rules',
			'phpbb_autogroups_types',
			$this->root_path,
			$this->php_ext
		);
		$this->phpbb_container->set($membership->get_condition_type(), $membership);
		$this->db->sql_query('UPDATE phpbb_autogroups_rules
			SET autogroups_type_id = 2, autogroups_group_id = 2, autogroups_min_value = 1, autogroups_max_value = 0
			WHERE autogroups_id = 2');
		$this->db->sql_query('UPDATE ' . USERS_TABLE . ' SET user_type = ' . (int) $user_type . ' WHERE user_id = 2');
		$this->helper_update_user_data(2, 3);

		$this->get_manager()->sync_autogroups(1);

		$groups = $this->helper->get_users_groups(array(2));
		self::assertSame($remains_in_group, in_array(2, array_map('intval', $groups[2]), true));
	}

	/**
	 * Cover qualification, failure, and exclusion under a sibling post-count rule.
	 *
	 * @return array Post counts, sibling rule exclusions, and expected membership
	 */
	public static function same_type_rule_resync_cases()
	{
		return array(
			'second rule qualifies' => array(150, '', true),
			'neither rule qualifies' => array(50, '', false),
			'second rule excludes the member' => array(150, '[1]', false),
		);
	}

	/**
	 * A sibling post-count rule protects a member only if the user qualifies and is eligible.
	 *
	 * @dataProvider same_type_rule_resync_cases
	 * @param int $count The user’s post count
	 * @param string $excluded_groups JSON-encoded group IDs excluded by the sibling rule, or an empty string
	 * @param bool $remains_in_group Whether the user should retain group membership
	 * @return void
	 */
	public function test_resync_posts_with_second_posts_rule($count, $excluded_groups, $remains_in_group)
	{
		$this->set_up_two_posts_rules($excluded_groups);
		$this->helper_update_user_data(2, $count);

		$this->get_manager()->sync_autogroups(1);

		$groups = $this->helper->get_users_groups(array(2));
		self::assertSame($remains_in_group, in_array(2, array_map('intval', $groups[2]), true));
	}

	/**
	 * Repeated submissions preserve membership under the sibling rule without sending notifications.
	 *
	 * @return void
	 */
	public function test_post_submissions_keep_member_qualifying_under_second_posts_rule()
	{
		$this->set_up_two_posts_rules();
		$dispatcher = new \phpbb\event\dispatcher();
		$dispatcher->addSubscriber(new \phpbb\autogroups\event\listener($this->get_manager(), $this->user));
		$this->notification_manager->expects(self::never())->method('add_notifications');

		foreach (range(150, 153) as $count)
		{
			$this->helper_update_user_data(2, $count);
			$dispatcher->trigger_event('core.submit_post_end', array('data' => array('poster_id' => 2)));

			$groups = $this->helper->get_users_groups(array(2));
			self::assertContains(2, array_map('intval', $groups[2]));
		}
	}

	/**
	 * Cover both rule orders and a newly joined group that exempts the user from removal.
	 *
	 * @return array Rule orders, removal-rule exclusions, and expected membership
	 */
	public static function overlapping_rule_orders()
	{
		return array(
			'excluded group added first' => array(array(3, 1, 2), '', false),
			'excluded group added last' => array(array(1, 2, 3), '', false),
			'new group excludes the removal rule' => array(array(1, 2, 3), '[4]', true),
		);
	}

	/**
	 * Removals account for memberships added during the same check regardless of rule order.
	 *
	 * @dataProvider overlapping_rule_orders
	 * @param array $rule_order Rule IDs in evaluation order
	 * @param string $removal_rule_exclusions JSON-encoded group IDs excluded by the removal rule, or an empty string
	 * @param bool $remains_in_group Whether the user should retain the original group membership
	 * @return void
	 */
	public function test_overlapping_rules_use_new_group_membership_for_removals($rule_order, $removal_rule_exclusions, $remains_in_group)
	{
		$this->set_up_two_posts_rules('[4]');
		$this->db->sql_query('UPDATE phpbb_autogroups_rules
			SET ' . $this->db->sql_build_array('UPDATE', array('autogroups_excluded_groups' => $removal_rule_exclusions)) . '
			WHERE autogroups_id = 1');
		$this->db->sql_query('UPDATE phpbb_autogroups_rules SET autogroups_min_value = 100 WHERE autogroups_id = 3');
		$this->helper_update_user_data(2, 150);

		$condition = $this->get_condition_with_rule_order($rule_order);
		$condition->check($condition->get_users_for_condition(array('users' => 2)));

		$groups = array_map('intval', $this->helper->get_users_groups(array(2))[2]);
		self::assertSame($remains_in_group, in_array(2, $groups, true));
		self::assertContains(4, $groups);
	}

	/**
	 * Cover one-way exclusions, chained exclusions, and cycles in different rule orders.
	 *
	 * @return array Rule orders, exclusions for groups 2 and 4, and expected additions
	 */
	public static function competing_addition_cases()
	{
		return array(
			'excluding rule first' => array(array(2, 3), '', '', array(4)),
			'excluding rule last' => array(array(3, 2), '', '', array(4)),
			'excluded addition blocked by another rule' => array(array(2, 3, 1), '', '[2]', array(2, 3)),
			'mutually exclusive additions' => array(array(2, 3), '', '[3]', array()),
			'group depending on a cycle evaluated first' => array(array(1, 2, 3), '[3]', '[3]', array(2)),
			'group depending on a cycle evaluated last' => array(array(3, 2, 1), '[3]', '[3]', array(2)),
		);
	}

	/**
	 * Resolve competing additions in one check and make no changes on the next check.
	 *
	 * @dataProvider competing_addition_cases
	 * @param array $rule_order Rule IDs in evaluation order
	 * @param string $group_two_exclusions JSON-encoded group IDs excluded by the rule for group 2, or an empty string
	 * @param string $group_four_exclusions JSON-encoded group IDs excluded by the rule for group 4, or an empty string
	 * @param array $expected_groups IDs of the groups the user should join
	 * @return void
	 */
	public function test_competing_additions_respect_group_exclusions($rule_order, $group_two_exclusions, $group_four_exclusions, $expected_groups)
	{
		$this->db->sql_query('UPDATE phpbb_autogroups_rules
			SET ' . $this->db->sql_build_array('UPDATE', array(
				'autogroups_max_value' => 0,
				'autogroups_excluded_groups' => $group_two_exclusions,
			)) . '
			WHERE autogroups_id = 1');
		$this->db->sql_query("UPDATE phpbb_autogroups_rules SET autogroups_excluded_groups = '[4]' WHERE autogroups_id = 2");
		$this->db->sql_query('UPDATE phpbb_autogroups_rules
			SET ' . $this->db->sql_build_array('UPDATE', array(
				'autogroups_min_value' => 100,
				'autogroups_excluded_groups' => $group_four_exclusions,
			)) . '
			WHERE autogroups_id = 3');
		$this->helper_update_user_data(3, 150);

		$condition = $this->get_condition_with_rule_order($rule_order, array('add_users_to_group', 'remove_users_from_group'));
		$condition->expects(self::exactly(count($expected_groups)))->method('add_users_to_group')
			->willReturnCallback(array($this->get_condition(), 'add_users_to_group'));
		$condition->expects(self::never())->method('remove_users_from_group');
		$users = $condition->get_users_for_condition(array('users' => 3));
		$condition->check($users);

		$groups = array_map('intval', $this->helper->get_users_groups(array(3))[3]);
		self::assertEqualsCanonicalizing($expected_groups, array_values(array_intersect($groups, array(2, 3, 4))));

		$condition->check($users);
		self::assertEqualsCanonicalizing($groups, array_map('intval', $this->helper->get_users_groups(array(3))[3]));
	}

	/**
	 * Cover the addition rule running before or after the removal rule.
	 *
	 * @return array Rule ID orders for the same membership transition
	 */
	public static function removal_unlocks_addition_orders()
	{
		return array(
			'addition rule first' => array(array(2, 1)),
			'removal rule first' => array(array(1, 2)),
		);
	}

	/**
	 * Leaving one group unlocks the new default group in the same check without a second write.
	 *
	 * @dataProvider removal_unlocks_addition_orders
	 * @param array $rule_order Rule IDs in evaluation order
	 * @return void
	 */
	public function test_removal_unlocks_addition_in_one_check($rule_order)
	{
		$this->db->sql_query("UPDATE phpbb_autogroups_rules SET autogroups_excluded_groups = '[2]' WHERE autogroups_id = 2");
		$this->db->sql_query('UPDATE ' . GROUPS_TABLE . ' SET autogroup_default_exempt = 1 WHERE group_id = 2');
		$this->helper_update_user_data(2, 150);

		$condition = $this->get_condition_with_rule_order($rule_order, array('add_users_to_group', 'remove_users_from_group'));
		$real_condition = $this->get_condition();
		$condition->expects(self::once())->method('add_users_to_group')->willReturnCallback(array($real_condition, 'add_users_to_group'));
		$condition->expects(self::once())->method('remove_users_from_group')->willReturnCallback(array($real_condition, 'remove_users_from_group'));

		$users = $condition->get_users_for_condition(array('users' => 2));
		$condition->check($users);
		self::assertEqualsCanonicalizing(array(1, 3), array_map('intval', $this->helper->get_users_groups(array(2))[2]));
		self::assertSame(3, (int) $this->helper_default_groups(array(2))[2]);

		$condition->check($users);
		self::assertEqualsCanonicalizing(array(1, 3), array_map('intval', $this->helper->get_users_groups(array(2))[2]));
		self::assertSame(3, (int) $this->helper_default_groups(array(2))[2]);
	}

	/**
	 * Cover a disabled sibling condition for a qualifying and an ineligible member.
	 *
	 * @return array Post counts and expected groups when the sibling condition is unavailable
	 */
	public static function disabled_condition_cases()
	{
		return array(
			'qualifying member stays' => array(15, array(1, 2)),
			'ineligible member leaves' => array(5, array(1)),
		);
	}

	/**
	 * A disabled condition does not prevent the active rule from deciding membership.
	 *
	 * @dataProvider disabled_condition_cases
	 * @param int $post_count The user’s post count
	 * @param array $expected_groups IDs of the user’s groups after the check
	 * @return void
	 */
	public function test_disabled_sibling_condition_does_not_block_check($post_count, $expected_groups)
	{
		$this->db->sql_query("UPDATE phpbb_autogroups_types SET autogroups_type_name = 'phpbb.autogroups.type.disabled' WHERE autogroups_type_id = 2");
		$this->db->sql_query('UPDATE phpbb_autogroups_rules SET autogroups_type_id = 2, autogroups_group_id = 2 WHERE autogroups_id = 2');
		$this->helper_update_user_data(2, $post_count);

		$this->get_manager()->check_condition($this->condition_type, array('users' => 2));

		self::assertEqualsCanonicalizing($expected_groups, array_map('intval', $this->helper->get_users_groups(array(2))[2]));
	}

	/**
	 * Skip sibling condition data when the active rule already keeps the user in the group.
	 *
	 * @return void
	 */
	public function test_qualifying_member_does_not_need_sibling_condition_data()
	{
		$this->db->sql_query('UPDATE phpbb_autogroups_rules SET autogroups_type_id = 2, autogroups_group_id = 2 WHERE autogroups_id = 2');
		$this->helper_update_user_data(2, 15);
		$membership = $this->createMock(\phpbb\autogroups\conditions\type\membership::class);
		$membership->expects(self::never())->method('get_users_for_condition');
		$this->phpbb_container->set('phpbb.autogroups.type.membership', $membership);

		$this->get_manager()->check_condition($this->condition_type, array('users' => 2));
		self::assertContains(2, array_map('intval', $this->helper->get_users_groups(array(2))[2]));
	}

	/**
	 * ACP Resync stays scoped to the selected rule even when a removal unlocks a sibling rule.
	 *
	 * @return void
	 */
	public function test_resync_does_not_apply_another_rule_unblocked_by_removal()
	{
		$this->db->sql_query("UPDATE phpbb_autogroups_rules SET autogroups_excluded_groups = '[2]' WHERE autogroups_id = 2");
		$this->helper_update_user_data(2, 150);

		$this->get_manager()->sync_autogroups(1);

		self::assertSame(array(1), array_map('intval', $this->helper->get_users_groups(array(2))[2]));
	}

	/**
	 * Cover which exempt destination is set first when multiple rules request a default group.
	 *
	 * @return array Rule ID orders and expected default group IDs
	 */
	public static function exempt_default_rule_orders()
	{
		return array(
			'overlapping group first' => array(array(1, 2, 3), 2),
			'other group first' => array(array(2, 1, 3), 3),
		);
	}

	/**
	 * Combining membership writes preserves the first exempt default selected by rule order.
	 *
	 * @dataProvider exempt_default_rule_orders
	 * @param array $rule_order Rule IDs in evaluation order
	 * @param int $expected_default ID of the expected default group
	 * @return void
	 */
	public function test_overlapping_rules_preserve_first_exempt_default($rule_order, $expected_default)
	{
		$this->db->sql_query('UPDATE ' . GROUPS_TABLE . ' SET autogroup_default_exempt = 1 WHERE group_id IN (2, 3)');
		$this->db->sql_query('UPDATE phpbb_autogroups_rules SET autogroups_max_value = 0 WHERE autogroups_id = 1');
		$this->db->sql_query('UPDATE phpbb_autogroups_rules
			SET autogroups_group_id = 2, autogroups_min_value = 100, autogroups_default = 1
			WHERE autogroups_id = 3');
		$this->helper_update_user_data(1, 150);

		$condition = $this->get_condition_with_rule_order($rule_order, array('add_users_to_group', 'remove_users_from_group'));
		$condition->expects(self::exactly(2))->method('add_users_to_group')
			->willReturnCallback(array($this->get_condition(), 'add_users_to_group'));
		$condition->expects(self::never())->method('remove_users_from_group');
		$users = $condition->get_users_for_condition(array('users' => 1));
		$condition->check($users);

		self::assertEqualsCanonicalizing(array(1, 2, 3, 5), array_map('intval', $this->helper->get_users_groups(array(1))[1]));
		self::assertSame($expected_default, (int) $this->helper_default_groups(array(1))[1]);

		$condition->check($users);
		self::assertSame($expected_default, (int) $this->helper_default_groups(array(1))[1]);
	}

	/**
	 * Build a database-backed post-count condition with a fixed rule order.
	 *
	 * @param array $rule_order Rule IDs to load in the given order
	 * @param array $mocked_methods Additional method names to mock
	 * @return \phpbb\autogroups\conditions\type\posts&\PHPUnit\Framework\MockObject\MockObject The partial mock
	 */
	private function get_condition_with_rule_order($rule_order, $mocked_methods = array())
	{
		$rules = array_column($this->get_condition()->get_group_rules(), null, 'autogroups_id');
		$condition = $this->getMockBuilder(\phpbb\autogroups\conditions\type\posts::class)
			->setConstructorArgs(array(
				$this->phpbb_container,
				$this->db,
				$this->lang,
				'phpbb_autogroups_rules',
				'phpbb_autogroups_types',
				$this->root_path,
				$this->php_ext,
			))
			->onlyMethods(array_merge(array('get_group_rules'), $mocked_methods))
			->getMock();
		$condition->method('get_group_rules')->willReturn(array_map(function ($rule_id) use ($rules) {
			return $rules[$rule_id];
		}, $rule_order));

		return $condition;
	}

	/**
	 * Point two post-count rules with different ranges at the same group.
	 *
	 * @param string $excluded_groups JSON-encoded group IDs excluded by the second rule, or an empty string
	 * @return void
	 */
	private function set_up_two_posts_rules($excluded_groups = '')
	{
		$this->db->sql_query('UPDATE phpbb_autogroups_rules
			SET autogroups_min_value = 1, autogroups_max_value = 10
			WHERE autogroups_id = 1');
		$this->db->sql_query('UPDATE phpbb_autogroups_rules
			SET ' . $this->db->sql_build_array('UPDATE', array(
				'autogroups_group_id' => 2,
				'autogroups_max_value' => 0,
				'autogroups_excluded_groups' => $excluded_groups,
			)) . '
			WHERE autogroups_id = 2');
	}

	public function test_bulk_approval_skips_intermediate_membership_changes()
	{
		$this->db->sql_query('UPDATE ' . POSTS_TABLE . ' SET poster_id = 1 WHERE post_id = 106');
		$dispatcher = new \phpbb\event\dispatcher();
		$dispatcher->addSubscriber(new \phpbb\autogroups\event\listener($this->get_manager(), $this->user));
		$this->notification_manager->expects(self::never())->method('add_notifications');

		// Rule 1 applies at 20 posts, but the batch takes this author from 19 to 21.
		$this->helper_update_user_data(1, 20);
		$dispatcher->trigger_event('core.set_post_visibility_after', array(
			'topic_id' => 50,
			'post_id' => array(102),
			'data' => array('post_visibility' => ITEM_APPROVED),
		));
		$this->helper_update_user_data(1, 21);
		$dispatcher->trigger_event('core.set_post_visibility_after', array(
			'topic_id' => 51,
			'post_id' => array(106),
			'data' => array('post_visibility' => ITEM_APPROVED),
		));
		$dispatcher->trigger_event('core.approve_posts_after', array());

		$groups = $this->helper->get_users_groups(array(1));
		self::assertNotContains(2, array_map('intval', $groups[1]));
		self::assertSame(1, (int) $this->helper_default_groups(array(1))[1]);
	}

	/**
	 * Mock settings in the database:
	 * Post count between 10 - 20 adds to group 2 as default
	 * Post count between 100 - 200 adds to group 3 as default
	 * Post count between 500 - unlimited adds to group 4 (no default)
	 *
	 * User 1 is already a member of groups 1 and 5 (1 is default)
	 * User 2 is already a member of groups 1 and 2 (2 is default)
	 * User 3 is already a member of group 5 (5 is default)
	 *
	 * @return array Array of test data
	 */
	public static function check_condition_test_data()
	{
		return array(
			array(
				array(1 => 10), // user 1 has 10 posts
				array(1 => array(1, 2, 5)), // user added to group 2
				array(1 => 2), // default
				array('action' => 'sync'),
			),
			array(
				array(1 => 0), // user 1 has 0 posts
				array(1 => array(1, 5)), // user not added to any group
				array(1 => 1), // default
				array('action' => 'sync'),
			),
			array(
				array(1 => 21), // user 1 has 21 posts
				array(1 => array(1, 5)), // user not added to any group
				array(1 => 1), // default
				array('action' => 'sync'),
			),
			array(
				array(1 => 21), // user 1 has 21 posts
				array(1 => array(1, 5)), // user not added to any group
				array(1 => 1), // default
				array('action' => 'sync'),
			),
			array(
				array(1 => 100), // user 1 has 100 posts
				array(1 => array(1, 3, 5)), // user added to group 3
				array(1 => 3), // default
				array('action' => 'sync'),
			),
			array(
				array(1 => 200), // user 1 has 200 posts
				array(1 => array(1, 3, 5)), // user added to group 3
				array(1 => 3), // default
				array('action' => 'sync'),
			),
			array(
				array(1 => 500), // user 1 has 500 posts
				array(1 => array(1, 4, 5)), // user added to group 4
				array(1 => 1), // default
				array('action' => 'sync'),
			),
			array(
				array(1 => 1000), // user 1 has 1000 posts
				array(1 => array(1, 4, 5)), // user added to group 4
				array(1 => 1), // default
				array('action' => 'sync'),
			),
			array(
				array(2 => 15), // user 2 has 15 posts
				array(2 => array(1, 2)), // user remains in groups 1 and 2
				array(2 => 2), // default
				array('action' => 'sync'),
			),
			array(
				array(2 => 150), // user 2 has 150 posts
				array(2 => array(1, 3)), // user removed from group 2, added to group 3
				array(2 => 3), // default
				array('action' => 'sync'),
			),
			array(
				array(2 => 1500), // user 2 has 1500 posts
				array(2 => array(1, 4)), // user removed from group 2, added to group 4
				array(2 => 1), // default
				array('action' => 'sync'),
			),
			array(
				array(3 => 15), // user 3 has 15 posts
				array(3 => array(2, 5)), // user added to group 2
				array(3 => 5), // default remains on group 5
				array('action' => 'sync'),
			),
			array(
				array(
					1 => 15, // user 1 has 15 posts
					2 => 15, // user 2 has 15 posts
				),
				array(
					1 => array(1, 2, 5), // user 1 added to group 2
					2 => array(1, 2), // user 2 remains in groups 1 and 2
				),
				array(
					1 => 2, // default
					2 => 2, // default
				),
				array('action' => 'sync'),
			),
			array(
				array(
					1 => 1000, // user 1 has 1000 posts
					2 => 1000, // user 2 has 1000 posts
				),
				array(
					1 => array(1, 4, 5), // user 1 added to group 4
					2 => array(1, 4), // user 2 removed from group 2, added to group 4
				),
				array(
					1 => 1, // default
					2 => 1, // default
				),
				array('action' => 'sync'),
			),
			array(
				array(
					1 => 299, // user 1 has 299 posts
					2 => 301, // user 2 has 301 posts
					3 => 399, // user 3 has 309 posts
				),
				array(
					1 => array(1, 5), // user 1 not added to group 4 (not enough posts)
					2 => array(1), // user 2 removed from group 2, but not added to group 4 (in an excluded group)
					3 => array(4, 5), // user 3 added to group 4 (has enough posts and not in an excluded group)
				),
				array(
					1 => 1, // default
					2 => 1, // default
					3 => 5, // default
				),
				array('action' => 'sync'),
			),
			array(
				array(0 => 0),
				array(),
				array(),
				array('action' => 'sync'),
			),
			array(
				array(),
				array(),
				array(),
				array(),
			),
		);
	}

	/**
	 * Mock settings in the database:
	 * Post count between 10 - 20 adds to group 2 as default
	 * Post count between 100 - 200 adds to group 3 as default
	 * Post count between 500 - unlimited adds to group 4 (no default)
	 *
	 * User 1 is already a member of groups 1 and 5 (1 is default)
	 * User 2 is already a member of groups 1 and 2 (2 is default)
	 *
	 * @return array Array of test data
	 */
	public static function check_no_options_test_data()
	{
		return array(
			array(1, 10, array(1, 5)),
			array(2, 1500, array(1, 2)),
		);
	}

	/**
	 * Test the check method, not passing it user ids.
	 * If the posts class does not receive a user_id array or
	 * a sync action is not performed, it results in no changes.
	 *
	 * @dataProvider check_no_options_test_data
	 */
	public function test_check_no_options($user_id, $post_count, $expected)
	{
		// Update the user post count
		$this->helper_update_user_data($user_id, $post_count);

		// Instantiate the condition
		$condition = $this->get_condition();

		// Check the user and perform auto group
		$check_users = $condition->get_users_for_condition();
		$condition->check($check_users);

		// Get the user's groups
		$result = $this->helper->get_users_groups($user_id);

		sort($result[$user_id]);

		// Assert the user's groups are unchanged
		self::assertEquals($expected, $result[$user_id]);
	}

	public static function visibility_change_data()
	{
		return array(
			'single soft delete' => array(100, ITEM_DELETED, array(2 => 7), 1),
			'bulk soft delete' => array(array(100, 101), ITEM_DELETED, array(2 => 7, 3 => 9), 1),
			'topic restore' => array(false, ITEM_APPROVED, array(1 => 3, 2 => 7), 1),
			'reapproval pending' => array(102, ITEM_REAPPROVE, array(), 0),
		);
	}

	/**
	 * @dataProvider visibility_change_data
	 */
	public function test_get_users_for_visibility_change($post_id, $visibility, $expected, $expected_queries)
	{
		$this->helper_update_user_data(1, 3);
		$this->helper_update_user_data(2, 7);
		$this->helper_update_user_data(3, 9);

		$condition = $this->get_condition();
		$queries_before = $this->db->sql_num_queries();
		$users = $condition->get_users_for_condition(array(
			'visibility_change' => array(
				'topic_id' => 50,
				'post_id' => $post_id,
				'data' => array(
					'post_visibility' => $visibility,
					'post_delete_time' => 200,
					'post_delete_user' => 2,
				),
			),
		));

		self::assertSame($expected_queries, $this->db->sql_num_queries() - $queries_before);
		$counts = array_map('intval', array_column($users, 'user_posts', 'user_id'));
		ksort($counts);
		self::assertSame($expected, $counts);
	}

	/**
	 * Update the database with new post count values for a user
	 *
	 * @param int $user_id
	 * @param int $data The number of posts a user has
	 */
	public function helper_update_user_data(int $user_id, int $data)
	{
		$sql = 'UPDATE ' . USERS_TABLE . '
			SET user_posts = ' . (int) $data . '
			WHERE user_id = ' . (int) $user_id;
		$this->db->sql_query($sql);
	}

	/**
	 * Cover visibility states and deletion paths where post counts may change at different times.
	 *
	 * @return array Deletion paths, rule limits, initial and final counts, and expected memberships
	 */
	public static function post_deletion_cases()
	{
		return array(
			'disapproved post at minimum' => array(ITEM_UNAPPROVED, false, 3, 0, 3, 3, true),
			'permanent deletion of soft-deleted post' => array(ITEM_DELETED, false, 3, 0, 3, 3, true),
			'first post disapproved' => array(ITEM_UNAPPROVED, false, 0, 10, 0, 0, true),
			'MCP hard delete lands at minimum' => array(ITEM_APPROVED, false, 3, 0, 4, 3, true),
			'posting page hard delete lands below minimum' => array(ITEM_APPROVED, true, 3, 0, 3, 2, false),
			'posting page hard delete lands at minimum' => array(ITEM_APPROVED, true, 3, 0, 4, 3, true),
		);
	}

	/**
	 * Evaluate post-count membership after phpBB finishes hard deletion.
	 *
	 * @dataProvider post_deletion_cases
	 * @param int $visibility The post’s visibility before deletion
	 * @param bool $posting_page Whether to use the posting page deletion path
	 * @param int $min Minimum post count required by the rule
	 * @param int $max Maximum post count, or zero for no upper limit
	 * @param int $initial_count The author’s post count before deletion
	 * @param int $final_count The expected post count after deletion
	 * @param bool $remains_in_group Whether the author should retain group membership
	 * @return void
	 */
	public function test_post_deletion_uses_final_count($visibility, $posting_page, $min, $max, $initial_count, $final_count, $remains_in_group)
	{
		global $auth, $config, $phpbb_dispatcher, $user;

		require_once $this->root_path . 'includes/functions_admin.' . $this->php_ext;
		require_once $this->root_path . 'includes/functions_posting.' . $this->php_ext;

		if (class_exists(\phpbb\search\search_backend_factory::class))
		{
			$search_backend = $this->createMock(\phpbb\search\backend\search_backend_interface::class);
			$search_backend_factory = $this->createMock(\phpbb\search\search_backend_factory::class);
			$search_backend_factory->method('get_active')->willReturn($search_backend);
			$this->phpbb_container->set('search.backend_factory', $search_backend_factory);
		}
		else
		{
			$config['search_type'] = 'phpbb_mock_search';
		}
		$config['load_db_track'] = false;
		$phpbb_dispatcher = new \phpbb\event\dispatcher();
		$phpbb_dispatcher->addSubscriber(new \phpbb\autogroups\event\listener($this->get_manager(), $this->user));
		$this->phpbb_container->set('attachment.manager', $this->createMock(\phpbb\attachment\manager::class));

		$this->db->sql_query('UPDATE phpbb_autogroups_rules
			SET autogroups_min_value = ' . (int) $min . ', autogroups_max_value = ' . (int) $max . '
			WHERE autogroups_id = 1');
		$this->db->sql_query('UPDATE ' . POSTS_TABLE . ' SET post_visibility = ' . (int) $visibility . ' WHERE post_id = 100');
		$this->helper_update_user_data(2, $initial_count);

		if ($posting_page)
		{
			$this->phpbb_container->set('content.visibility', new \phpbb\content_visibility(
				$auth, $config, $phpbb_dispatcher, $this->db, $user, $this->root_path, $this->php_ext,
				FORUMS_TABLE, POSTS_TABLE, TOPICS_TABLE, USERS_TABLE
			));
			$data = array(
				'topic_first_post_id' => 99,
				'topic_last_post_id' => 108,
				'post_visibility' => $visibility,
				'post_postcount' => 1,
				'poster_id' => 2,
				'post_reported' => 0,
				'post_time' => 0,
			);
			delete_post(0, 50, 100, $data);
		}
		else
		{
			self::assertSame(1, delete_posts('post_id', array(100), false, false));
		}

		$phpbb_dispatcher->trigger_event('core.garbage_collection');
		$users = $this->get_condition()->get_users_for_condition(array('users' => 2));
		self::assertSame($final_count, (int) $users[2]['user_posts']);
		$groups = $this->helper->get_users_groups(array(2));
		self::assertSame($remains_in_group, in_array(2, array_map('intval', $groups[2]), true));
	}
}
