<?php
/**
*
* Auto Groups extension for the phpBB Forum Software package.
*
* @copyright (c) 2014 phpBB Limited <https://www.phpbb.com>
* @license GNU General Public License, version 2 (GPL-2.0)
*
*/

namespace phpbb\autogroups\conditions\type;

/**
 * Auto Groups Posts class
 */
class posts extends \phpbb\autogroups\conditions\type\base
{
	/**
	 * Get condition type
	 *
	 * @return string Condition type
	 * @access public
	 */
	public function get_condition_type()
	{
		return 'phpbb.autogroups.type.posts';
	}

	/**
	 * Get condition field (this is the field to check)
	 *
	 * @return string Condition field name
	 * @access public
	 */
	public function get_condition_field()
	{
		return 'user_posts';
	}

	/**
	 * Get condition type name
	 *
	 * @return string Condition type name
	 * @access public
	 */
	public function get_condition_type_name()
	{
		return $this->language->lang('AUTOGROUPS_TYPE_POSTS');
	}

	/**
	 * Get users to apply to this condition
	 * Checks supplied users, authors affected by a visibility change, or all users during a sync.
	 *
	 * @param array $options Array of optional data
	 * @return array Array of users ids as keys and their condition data as values
	 * @access public
	 */
	public function get_users_for_condition($options = array())
	{
		// The user data this condition needs to check
		$condition_data = array(
			$this->get_condition_field(),
		);

		// Merge default options, empty user array as the default
		$options = array_merge(array(
			'users'		=> array(),
			'action'	=> '',
		), $options);

		if (isset($options['visibility_change']))
		{
			$options['visibility_changes'] = array($options['visibility_change']);
		}

		if (isset($options['visibility_changes']))
		{
			$filters = array();
			foreach ($options['visibility_changes'] as $change)
			{
				if (in_array($change['data']['post_visibility'], array(ITEM_APPROVED, ITEM_DELETED)))
				{
					$filters[] = '(' . $this->visibility_post_filter($change) . ')';
				}
			}
			if (!$filters)
			{
				return array();
			}

			$where_sql = 'user_id IN (SELECT poster_id FROM ' . POSTS_TABLE . '
				WHERE post_postcount = 1 AND (' . implode(' OR ', $filters) . '))';
		}
		else
		{
			$user_ids = $this->helper->prepare_users_for_query($options['users']);
			$where_sql = $this->db->sql_in_set('user_id', $user_ids, $options['action'] === 'sync', true);
		}

		// Get data for the users to be checked (exclude bots and guests)
		$sql = 'SELECT user_id, ' . implode(', ', $condition_data) . '
			FROM ' . USERS_TABLE . '
			WHERE ' . $where_sql . '
				AND user_type <> ' . USER_IGNORE;
		$result = $this->db->sql_query($sql);

		$user_data = array();
		while ($row = $this->db->sql_fetchrow($result))
		{
			$user_data[$row['user_id']] = $row;
		}
		$this->db->sql_freeresult($result);

		return $user_data;
	}

	/**
	 * Build a SQL filter for posts affected by a visibility change.
	 *
	 * @param array $change Topic ID, post IDs (or false for the whole topic), and updated post visibility data
	 * @return string SQL condition matching the affected posts
	 */
	protected function visibility_post_filter(array $change)
	{
		$data = $change['data'];
		$sql = 'topic_id = ' . (int) $change['topic_id'] . '
				AND post_visibility = ' . (int) $data['post_visibility'];

		if ($change['post_id'])
		{
			$sql .= ' AND ' . $this->db->sql_in_set('post_id', array_map('intval', (array) $change['post_id']));
		}
		else
		{
			// A topic restore can leave posts from earlier deletions untouched.
			$sql .= ' AND post_delete_time = ' . (int) $data['post_delete_time'] . '
				AND post_delete_user = ' . (int) $data['post_delete_user'];
		}

		return $sql;
	}

	/**
	 * Check condition
	 *
	 * @param array $user_row Array of user data to perform checks on
	 * @param array $options  Array of optional data
	 * @return void
	 * @access public
	 */
	public function check($user_row, $options = array())
	{
		if (!$user_row)
		{
			return;
		}

		// Merge default options
		$options = array_merge(array(
			'action'	=> '',
		), $options);

		// We need to decrease the user's post count during post deletion
		// because the database does not yet have updated post counts.
		if ($options['action'] === 'delete')
		{
			foreach ($user_row as &$user_data)
			{
				$user_data['user_posts']--;
			}

			// Always unset a variable passed by reference in a foreach loop
			unset($user_data);
		}

		parent::check($user_row, $options);
	}
}
