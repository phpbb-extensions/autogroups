<?php
/**
*
* Auto Groups extension for the phpBB Forum Software package.
*
* @copyright (c) 2014 phpBB Limited <https://www.phpbb.com>
* @license GNU General Public License, version 2 (GPL-2.0)
*
*/

namespace phpbb\autogroups\event;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Event listener
 */
class listener implements EventSubscriberInterface
{
	/** @var \phpbb\autogroups\conditions\manager */
	protected $manager;

	/** @var \phpbb\user */
	protected $user;

	/** @var array Authors whose post counts need checking after hard deletion */
	protected $deleted_post_authors = array();

	/** @var array Post visibility changes pending approval checks */
	protected $approved_post_changes = array();

	/**
	 * Constructor
	 *
	 * @param \phpbb\autogroups\conditions\manager $manager Auto groups condition manager object
	 * @param \phpbb\user $user Current user
	 * @access public
	 */
	public function __construct(\phpbb\autogroups\conditions\manager $manager, \phpbb\user $user)
	{
		$this->manager = $manager;
		$this->user = $user;
	}

	/**
	 * Assign functions defined in this class to event listeners in the core
	 *
	 * @return array
	 * @static
	 * @access public
	 */
	public static function getSubscribedEvents()
	{
		return array(
			'core.delete_group_after'	=> 'delete_group_rules',
			'core.user_setup'			=> 'load_language_on_setup',

			// Auto Groups "Posts" listeners
			'core.submit_post_end'		=> 'submit_post_check',
			'core.delete_posts_after'	=> 'queue_deleted_post_authors',
			'core.set_post_visibility_after' => 'post_visibility_check',
			'core.approve_posts_after'		=> 'check_approved_posts',
			'core.approve_topics_after'		=> 'check_approved_posts',
			'core.garbage_collection'		=> array(array('check_approved_posts'), array('check_deleted_post_authors')),

			// Auto Groups "Warnings" listeners
			'core.mcp_warn_post_after'	=> 'add_warning_check',
			'core.mcp_warn_user_after'	=> 'add_warning_check',

			// Auto Groups "User Session" listeners
			'core.session_create_after'	=> [['last_visit_check'], ['membership_check']],

			// Auto Groups "Membership" listeners
			'core.user_add_after'			=> 'membership_check',
			'core.user_active_flip_after'	=> 'membership_check',
		);
	}

	/**
	 * Delete autogroups rules when their related group is deleted
	 *
	 * @param \phpbb\event\data $event The event object
	 * @return void
	 * @access public
	 */
	public function delete_group_rules($event)
	{
		$this->manager->purge_autogroups_group($event['group_id']);
	}

	/**
	 * Load common language files during user setup
	 *
	 * @param \phpbb\event\data $event The event object
	 * @return void
	 * @access public
	 */
	public function load_language_on_setup($event)
	{
		$lang_set_ext = $event['lang_set_ext'];
		$lang_set_ext[] = array(
			'ext_name' => 'phpbb/autogroups',
			'lang_set' => 'autogroups_common',
		);
		$event['lang_set_ext'] = $lang_set_ext;
	}

	/**
	 * Check user's post count after submitting a post for auto groups
	 *
	 * @param \phpbb\event\data $event The event object
	 * @return void
	 * @access public
	 */
	public function submit_post_check($event)
	{
		if (!isset($event['data']['poster_id']))
		{
			return;
		}

		$this->manager->check_condition('phpbb.autogroups.type.posts', array(
			'users'		=> $event['data']['poster_id'],
		));
	}

	/**
	 * Queue authors for a check after phpBB finishes hard deletion.
	 * Repeated deletions of posts by the same author require only one check.
	 *
	 * @param \phpbb\event\data $event Deletion event containing the affected poster IDs
	 * @return void
	 */
	public function queue_deleted_post_authors($event)
	{
		// The posting page updates user_posts after core.delete_posts_after.
		foreach ($event['poster_ids'] as $poster_id)
		{
			$this->deleted_post_authors[$poster_id] = $poster_id;
		}
	}

	/**
	 * Check final post counts before phpBB closes the database.
	 *
	 * @return void
	 */
	public function check_deleted_post_authors()
	{
		if (!$this->deleted_post_authors)
		{
			return;
		}

		$authors = array_values($this->deleted_post_authors);
		$this->deleted_post_authors = array();
		$this->manager->check_condition('phpbb.autogroups.type.posts', array('users' => $authors));
	}

	/**
	 * Check affected authors after phpBB updates their post counts.
	 *
	 * @param \phpbb\event\data $event The event object
	 * @return void
	 * @access public
	 */
	public function post_visibility_check($event)
	{
		$change = array(
			'topic_id' => $event['topic_id'],
			'post_id' => $event['post_id'],
			'data' => $event['data'],
		);

		// The MCP updates one topic at a time. Check authors after the whole batch.
		if ($change['data']['post_visibility'] == ITEM_APPROVED)
		{
			$this->approved_post_changes[] = $change;
			return;
		}

		$this->manager->check_condition('phpbb.autogroups.type.posts', array('visibility_change' => $change));
	}

	/**
	 * Check accumulated approvals at the end of an MCP batch or before phpBB closes the database.
	 */
	public function check_approved_posts()
	{
		if (!$this->approved_post_changes)
		{
			return;
		}

		$changes = $this->approved_post_changes;
		$this->approved_post_changes = array();
		$this->manager->check_condition('phpbb.autogroups.type.posts', array('visibility_changes' => $changes));
	}

	/**
	 * Check user's warnings count after receiving a warning for auto groups
	 *
	 * @param \phpbb\event\data $event The event object
	 * @return void
	 * @access public
	 */
	public function add_warning_check($event)
	{
		$this->manager->check_condition('phpbb.autogroups.type.warnings', array(
			'users'		=> $event['user_row']['user_id'],
		));
	}

	/**
	 * Check user's last visit status when they log in
	 *
	 * @param \phpbb\event\data $event The event object
	 * @return void
	 * @access public
	 */
	public function last_visit_check($event)
	{
		$user_id = $this->get_login_user_id($event['session_data']);
		if (null === $user_id)
		{
			return;
		}

		$this->manager->check_condition('phpbb.autogroups.type.lastvisit', array(
			'users'		=> $user_id,
		));
	}

	/**
	 * Check membership after user creation, activation, or login
	 *
	 * @param \phpbb\event\data $event The event object
	 * @return void
	 * @access public
	 */
	public function membership_check($event)
	{
		if ($event->offsetExists('session_data')) // core.session_create_after
		{
			$users = $this->get_login_user_id($event['session_data']);
		}
		else if ($event->offsetExists('user_id_ary')) // core.user_add_after
		{
			$users = $event['user_id_ary'];
		}
		else // core.user_active_flip_after
		{
			$users = $event['user_id'];
		}

		if (null === $users)
		{
			return;
		}

		$this->manager->check_condition('phpbb.autogroups.type.membership', array(
			'users'		=> $users,
		));
	}

	/**
	 * Get the session user ID for a login request.
	 *
	 * @param array $session_data Session data from core.session_create_after
	 * @return int|null
	 */
	private function get_login_user_id(array $session_data)
	{
		// phpBB can send updated user fields in place of the session data.
		$session_data += $this->user->data;

		if (isset($session_data['session_user_id'], $session_data['session_page']) && strpos($session_data['session_page'], 'login') !== false)
		{
			return $session_data['session_user_id'];
		}

		return null;
	}
}
