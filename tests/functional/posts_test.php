<?php
/**
 *
 * Auto Groups extension for the phpBB Forum Software package.
 *
 * @copyright (c) 2015 phpBB Limited <https://www.phpbb.com>
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 */

namespace phpbb\autogroups\tests\functional;

/**
 * @group functional
 */
class posts_test extends autogroups_base
{
	/**
	 * Test the auto groups posts type
	 */
	public function test_autogroups_posts()
	{
		$test_data = array(
			'type' => 'posts',
			'group_name' => 'test-posters',
			'min' => 1,
			'max' => 2,
		);

		// Create a new test group
		$group_id = $this->create_group($test_data['group_name']);
		self::assertNotNull($group_id, 'Failed to create a test group.');

		// Create a new auto group rule for the test group
		$autogroup_id = $this->create_autogroup_rule($test_data['type'], $group_id, $test_data['min'], $test_data['max']);
		self::assertNotNull($autogroup_id, 'Failed to create an auto group rule set.');

		// Create a new topic/post (will be a 2nd post adding admin to the group)
		$post = $this->create_topic(2, 'Auto Groups Test Post', 'This is a test post for the Auto Groups extension.');
		$this->assertInGroup(2, $test_data['group_name']);

		// Create a reply post (will be a 3rd post, removing admin from the group)
		$this->create_post(2, $post['topic_id'], 'Re: Auto Groups Test Post', 'This is a test post posted by the testing framework.');
		$this->assertNotInGroup(2, $test_data['group_name']);
	}

	public function test_posts_rule_after_soft_delete_and_restore()
	{
		$group_name = 'test-post-visibility';
		$group_id = $this->create_group($group_name);
		$this->create_autogroup_rule('posts', $group_id, 3, 0);
		$this->set_flood_interval(0);

		$username = 'post visibility author';
		$user_id = $this->create_user($username);
		$this->logout();
		$this->login($username);

		$topic = $this->create_topic(2, 'Post visibility rule', 'First counted post.');
		$topic_id = $topic['topic_id'];
		$this->create_post(2, $topic_id, 'Second counted post', 'Second counted post.');
		$post = $this->create_post(2, $topic_id, 'Third counted post', 'Third counted post.');
		$post_id = $post['post_id'];
		$this->assertInGroup($user_id, $group_name);

		$crawler = self::request('GET', "posting.php?mode=delete&f=2&p=$post_id&sid={$this->sid}");
		$crawler = self::submit($crawler->selectButton($this->lang('YES'))->form());
		$this->assertContainsLang('POST_DELETED', $crawler->text());
		$this->assertNotInGroup($user_id, $group_name);
		$this->logout();
		$this->login();
		$this->add_lang('mcp');

		$crawler = self::request('GET', "viewtopic.php?t=$topic_id&sid={$this->sid}");
		$form = $crawler->filter("#p$post_id")->selectButton($this->lang('RESTORE'))->form();
		$crawler = self::submit($form);
		$crawler = self::submit($crawler->selectButton($this->lang('YES'))->form());
		$this->assertContainsLang('POST_RESTORED_SUCCESS', $crawler->text());
		$this->assertInGroup($user_id, $group_name);

		$crawler = self::request('GET', "viewtopic.php?t=$topic_id&sid={$this->sid}");
		$crawler = self::$client->click($crawler->selectLink($this->lang('MCP_SHORT'))->link());
		$form = $crawler->selectButton($this->lang('SUBMIT'))->form();
		$form->disableValidation()->setValues([
			'action' => 'delete_post',
			'post_id_list' => [$post_id],
		]);
		$crawler = self::submit($form);
		$crawler = self::submit($crawler->selectButton($this->lang('YES'))->form());
		$this->assertContainsLang('POST_DELETED_SUCCESS', $crawler->text());
		$this->assertNotInGroup($user_id, $group_name);
	}
}
