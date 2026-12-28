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

	public function overlapping_membership_rule_cases()
	{
		return array(
			'active member qualifies by membership days' => array(USER_NORMAL, true),
			'inactive member is excluded by membership rule' => array(USER_INACTIVE, false),
		);
	}

	/** @dataProvider overlapping_membership_rule_cases */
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

	public function same_type_rule_resync_cases()
	{
		return array(
			'second rule qualifies' => array(150, '', true),
			'neither rule qualifies' => array(50, '', false),
			'second rule excludes the member' => array(150, '[1]', false),
		);
	}

	/** @dataProvider same_type_rule_resync_cases */
	public function test_resync_posts_with_second_posts_rule($count, $excluded_groups, $remains_in_group)
	{
		$this->set_up_two_posts_rules($excluded_groups);
		$this->helper_update_user_data(2, $count);

		$this->get_manager()->sync_autogroups(1);

		$groups = $this->helper->get_users_groups(array(2));
		self::assertSame($remains_in_group, in_array(2, array_map('intval', $groups[2]), true));
	}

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
	public function check_condition_test_data()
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
	public function check_no_options_test_data()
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

	public function visibility_change_data()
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
	public function helper_update_user_data($user_id, $data)
	{
		$sql = 'UPDATE ' . USERS_TABLE . '
			SET user_posts = ' . (int) $data . '
			WHERE user_id = ' . (int) $user_id;
		$this->db->sql_query($sql);
	}

	public function post_deletion_cases()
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

	/** @dataProvider post_deletion_cases */
	public function test_post_deletion_uses_final_count($visibility, $posting_page, $min, $max, $initial_count, $final_count, $remains_in_group)
	{
		global $auth, $config, $phpbb_dispatcher, $user;

		require_once $this->root_path . 'includes/functions_admin.' . $this->php_ext;
		require_once $this->root_path . 'includes/functions_posting.' . $this->php_ext;

		$config['search_type'] = 'phpbb_mock_search';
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

		$phpbb_dispatcher->dispatch('core.garbage_collection');
		$users = $this->get_condition()->get_users_for_condition(array('users' => 2));
		self::assertSame($final_count, (int) $users[2]['user_posts']);
		$groups = $this->helper->get_users_groups(array(2));
		self::assertSame($remains_in_group, in_array(2, array_map('intval', $groups[2]), true));
	}
}
