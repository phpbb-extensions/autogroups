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

use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Auto Groups base class
 */
abstract class base implements type_interface
{
	/** @var ContainerInterface */
	protected $container;

	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/** @var \phpbb\autogroups\conditions\type\helper */
	protected $helper;

	/** @var \phpbb\language\language */
	protected $language;

	/** @var string The database table the auto group rules are stored in */
	protected $autogroups_rules_table;

	/** @var string The database table the auto group types are stored in */
	protected $autogroups_types_table;

	/** @var string */
	protected $phpbb_root_path;

	/** @var string */
	protected $php_ext;

	/**
	 * Constructor
	 *
	 * @param ContainerInterface                $container              Service container interface
	 * @param \phpbb\db\driver\driver_interface $db                     Database object
	 * @param \phpbb\language\language          $language               Language object
	 * @param string                            $autogroups_rules_table Name of the table used to store auto group rules data
	 * @param string                            $autogroups_types_table Name of the table used to store auto group types data
	 * @param string                            $phpbb_root_path        phpBB root path
	 * @param string                            $php_ext                phpEx
	 *
	 * @access public
	 */
	public function __construct(ContainerInterface $container, \phpbb\db\driver\driver_interface $db, \phpbb\language\language $language, $autogroups_rules_table, $autogroups_types_table, $phpbb_root_path, $php_ext)
	{
		$this->container = $container;
		$this->db = $db;
		$this->language = $language;

		$this->autogroups_rules_table = $autogroups_rules_table;
		$this->autogroups_types_table = $autogroups_types_table;

		$this->phpbb_root_path = $phpbb_root_path;
		$this->php_ext = $php_ext;

		// Load the helper from the container instead of dependency injection to
		// help anyone extending auto groups avoid setting optional dependencies.
		$this->helper = $this->container->get('phpbb.autogroups.helper');

		if (!function_exists('group_user_add'))
		{
			include $this->phpbb_root_path . 'includes/functions_user.' . $this->php_ext;
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_group_rules($type = '')
	{
		$sql_array = array(
			'SELECT'	=> 'agr.*, agt.autogroups_type_name',
			'FROM'		=> array(
				$this->autogroups_rules_table => 'agr',
				$this->autogroups_types_table => 'agt',
				GROUPS_TABLE => 'g',
			),
			'WHERE'		=> 'agr.autogroups_type_id = agt.autogroups_type_id
				AND agr.autogroups_group_id = g.group_id
				AND g.group_type <> ' . GROUP_SPECIAL .
				($type ? " AND agt.autogroups_type_name = '" . $this->db->sql_escape($type) . "'" : ''),
		);
		$sql = $this->db->sql_build_query('SELECT', $sql_array);
		$result = $this->db->sql_query($sql, 7200);
		$rows = $this->db->sql_fetchrowset($result);
		$this->db->sql_freeresult($result);

		return $rows;
	}

	/**
	 * {@inheritdoc}
	 */
	public function add_users_to_group($user_id_ary, $group_rule_data)
	{
		$user_id_ary = $this->helper->prepare_users_for_query($user_id_ary);

		// Set this variable for readability in the code below
		$group_id = $group_rule_data['autogroups_group_id'];

		// Add user(s) to the group
		group_user_add($group_id, $user_id_ary);

		// Send notification
		if ($group_rule_data['autogroups_notify'])
		{
			$this->helper->send_notifications('group_added', $user_id_ary, $group_id);
		}

		// Set group as default?
		if ($group_rule_data['autogroups_default'])
		{
			// Get array of users exempt from default group switching
			$default_exempt_users = $this->helper->get_default_exempt_users();

			// Remove any exempt users from our main user array
			if (count($default_exempt_users))
			{
				$user_id_ary = array_diff($user_id_ary, $default_exempt_users);
			}

			// Set the current group as default for non-exempt users
			group_user_attributes('default', $group_id, $user_id_ary);
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function remove_users_from_group($user_id_ary, $group_rule_data)
	{
		$user_id_ary = $this->helper->prepare_users_for_query($user_id_ary);

		// Return if the user_id_array is empty
		if (!count($user_id_ary))
		{
			return;
		}

		// Set this variable for readability in the code below
		$group_id = $group_rule_data['autogroups_group_id'];

		// Delete user(s) from the group
		group_user_del($group_id, $user_id_ary);

		// Send notification
		if ($group_rule_data['autogroups_notify'])
		{
			$this->helper->send_notifications('group_removed', $user_id_ary, $group_id);
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function check($user_row, $options = array())
	{
		if (!$user_row)
		{
			return;
		}

		$group_rules = $this->get_group_rules();
		$active_rules = array_filter($group_rules, function ($rule) use ($options) {
			return $rule['autogroups_type_name'] === $this->get_condition_type() &&
				(!isset($options['rule_id']) || $rule['autogroups_id'] == $options['rule_id']);
		});
		if (!$active_rules)
		{
			return;
		}

		$user_groups = array_map(function ($groups) {
			return array_fill_keys($groups, true);
		}, $this->helper->get_users_groups(array_keys($user_row)));
		$operations = array();
		$exempt_groups = null;

		foreach ($this->prepare_candidates($group_rules, $active_rules, $user_row, $user_groups) as $user_id => $pending)
		{
			$memberships = isset($user_groups[$user_id]) ? $user_groups[$user_id] : array();
			foreach ($this->resolve_memberships($memberships, $pending) as list($add, $rule_indexes))
			{
				$default_rules = array();
				$notify = false;
				foreach ($rule_indexes as $rule_index)
				{
					$notify = $notify || !empty($group_rules[$rule_index]['autogroups_notify']);
					if ($add && !empty($group_rules[$rule_index]['autogroups_default']))
					{
						$default_rules[] = $rule_index;
					}
				}
				$operation_rule = $default_rules ? end($default_rules) : reset($rule_indexes);
				if (count($default_rules) > 1)
				{
					if ($exempt_groups === null)
					{
						$exempt_groups = array_fill_keys($this->helper->get_default_exempt_groups(), true);
					}
					// The first switch to an exempt group prevents later default switches.
					if (isset($exempt_groups[$group_rules[$operation_rule]['autogroups_group_id']]))
					{
						$operation_rule = reset($default_rules);
					}
				}
				$operations[$operation_rule][(int) $add][(int) $notify][] = $user_id;
			}
		}

		// Remove old default groups before checking whether users are exempt from switching defaults.
		foreach (array(0, 1) as $add)
		{
			foreach ($active_rules as $rule_index => $rule)
			{
				if (!isset($operations[$rule_index][$add]))
				{
					continue;
				}
				foreach ($operations[$rule_index][$add] as $notify => $user_ids)
				{
					$rule['autogroups_notify'] = (bool) $notify;
					if ($add)
					{
						$this->add_users_to_group($user_ids, $rule);
					}
					else
					{
						$this->remove_users_from_group($user_ids, $rule);
					}
				}
			}
		}
	}

	/**
	 * Build membership candidates from the active rules.
	 *
	 * An inactive rule for the same group can protect an existing member from removal.
	 * Only load sibling condition data for users who failed an active rule for their group.
	 * Yield candidates one group at a time when exclusions cannot depend on a membership change.
	 *
	 * @param array $group_rules All rules keyed by their original indexes
	 * @param array $active_rules Rules allowed to change membership, with the same indexes
	 * @param array $user_row Condition data keyed by user ID
	 * @param array $user_groups Starting membership sets keyed by user ID, then group ID
	 * @return \Generator Candidates keyed by user ID, then group ID. Each entry contains the matching
	 *     and failing rules, in that order. Both lists map rule indexes to excluded group ID sets.
	 */
	private function prepare_candidates($group_rules, $active_rules, $user_row, $user_groups)
	{
		$rules_by_group = array_fill_keys(array_column($active_rules, 'autogroups_group_id'), array());
		$excluded = array();
		$has_dependencies = false;
		foreach ($group_rules as $rule_index => $rule)
		{
			$group_id = $rule['autogroups_group_id'];
			if (isset($rules_by_group[$group_id]))
			{
				$rules_by_group[$group_id][$rule_index] = $rule;
				$groups = empty($rule['autogroups_excluded_groups']) ? array() : json_decode($rule['autogroups_excluded_groups'], true);
				$excluded[$rule_index] = array_fill_keys((array) $groups, true);
				$has_dependencies = $has_dependencies || (bool) array_intersect_key($excluded[$rule_index], $rules_by_group);
			}
		}

		$candidates = array();
		$field = $this->get_condition_field();
		$type = $this->get_condition_type();
		foreach ($rules_by_group as $group_id => $rules)
		{
			$active = array_intersect_key($rules, $active_rules);

			$removals = array();
			foreach ($user_row as $user_id => $row)
			{
				$is_member = isset($user_groups[$user_id][$group_id]);
				$value = isset($row[$field]) ? $row[$field] : null;
				$matching = $failing = array();
				foreach ($active as $rule_index => $rule)
				{
					if ($this->check_user_data($value, $rule))
					{
						$matching[$rule_index] = $excluded[$rule_index];
					}
					else if ($is_member)
					{
						$failing[$rule_index] = $excluded[$rule_index];
					}
				}
				if ($is_member ? $failing : $matching)
				{
					$candidates[$user_id][$group_id] = array($matching, $failing);
					if ($is_member)
					{
						$removals[] = $user_id;
					}
				}
			}

			$rows_by_type = array($type => $user_row);
			$siblings = $removals ? array_diff_key($rules, $active) : array();
			foreach ($siblings as $rule_index => $rule)
			{
				$sibling_type = $rule['autogroups_type_name'];
				if ($sibling_type !== $type && !$this->container->has($sibling_type))
				{
					continue;
				}
				$condition = $sibling_type === $type ? $this : $this->container->get($sibling_type);
				if (!isset($rows_by_type[$sibling_type]))
				{
					$rows_by_type[$sibling_type] = $condition->get_users_for_condition(array('users' => $removals));
				}
				$sibling_field = $condition->get_condition_field();
				foreach ($removals as $user_id)
				{
					if (isset($rows_by_type[$sibling_type][$user_id][$sibling_field]) &&
						$condition->check_user_data($rows_by_type[$sibling_type][$user_id][$sibling_field], $rule))
					{
						$candidates[$user_id][$group_id][0][$rule_index] = $excluded[$rule_index];
					}
				}
			}
			if (!$has_dependencies)
			{
				foreach ($candidates as $user_id => $pending)
				{
					yield $user_id => $pending;
				}
				$candidates = array();
			}
		}

		foreach ($candidates as $user_id => $pending)
		{
			yield $user_id => $pending;
		}
	}

	/**
	 * Resolve one user's membership changes before any groups are changed in the database.
	 *
	 * Keep starting memberships within closed exclusion cycles, then continue evaluating the
	 * groups that depend on them.
	 *
	 * @param array $memberships Starting membership set keyed by group ID
	 * @param array $pending Candidate rules keyed by group ID, as returned for one user by prepare_candidates()
	 * @return array Pairs of an addition flag (true for add, false for remove) and applicable rule indexes
	 */
	private function resolve_memberships($memberships, $pending)
	{
		$changes = $deferred_changes = array();
		$settled_memberships = array_diff_key($memberships, $pending);
		while ($pending)
		{
			$pending_count = count($pending);
			$dependencies = array();
			foreach ($pending as $group_id => list($matching, $failing))
			{
				$matched = $this->applicable_rules($matching, $settled_memberships, $pending);
				$dependencies[$group_id] = $matched['waiting'];
				if (isset($memberships[$group_id]))
				{
					$failed = $this->applicable_rules($failing, $settled_memberships, $pending);
					if (!$failed['applicable'])
					{
						$dependencies[$group_id] += $failed['waiting'];
					}
					if ($matched['applicable'] || (!$failed['applicable'] && !$failed['waiting']))
					{
						$settled_memberships[$group_id] = true;
						unset($pending[$group_id]);
					}
					else if (!$matched['waiting'] && $failed['applicable'])
					{
						if ($failed['waiting'])
						{
							$deferred_changes[] = array(false, $failing);
						}
						else
						{
							$changes[] = array(false, $failed['applicable']);
						}
						unset($pending[$group_id]);
					}
				}
				else if ($matched['applicable'] || !$matched['waiting'])
				{
					if ($matched['applicable'])
					{
						if ($matched['waiting'])
						{
							$deferred_changes[] = array(true, $matching);
						}
						else
						{
							$changes[] = array(true, $matched['applicable']);
						}
						$settled_memberships[$group_id] = true;
					}
					unset($pending[$group_id]);
				}
			}
			if (count($pending) === $pending_count)
			{
				$cycle_groups = $this->closed_cycles($dependencies);
				if (!$cycle_groups)
				{
					break;
				}
				$settled_memberships += array_intersect_key($memberships, $cycle_groups);
				$pending = array_diff_key($pending, $cycle_groups);
			}
		}

		if ($deferred_changes)
		{
			$final_memberships = $settled_memberships + array_intersect_key($memberships, $pending);
			foreach ($deferred_changes as list($add, $rules))
			{
				$changes[] = array($add, $this->applicable_rules($rules, $final_memberships, array())['applicable']);
			}
		}
		return $changes;
	}

	/**
	 * Find cycles with no external dependencies so their dependent groups can still be evaluated.
	 *
	 * @param array $dependencies Unsettled groups keyed by group ID, with each value a set of group IDs the group depends on
	 * @return array Set of group IDs that can retain their starting membership without waiting on another group
	 */
	private function closed_cycles($dependencies)
	{
		$reachable = $cycles = array();
		foreach (array_keys($dependencies) as $group_id)
		{
			$reachable[$group_id] = array();
			$remaining = array($group_id => true);
			while ($remaining)
			{
				$next = key($remaining);
				unset($remaining[$next]);
				$reachable[$group_id][$next] = true;
				$remaining += array_diff_key($dependencies[$next], $reachable[$group_id]);
			}
		}
		foreach ($reachable as $group_id => $groups)
		{
			foreach (array_keys($groups) as $other_group)
			{
				if (!isset($reachable[$other_group][$group_id]))
				{
					continue 2;
				}
			}
			$cycles[$group_id] = true;
		}
		return $cycles;
	}

	/**
	 * Find applicable rules and whether any still depend on an unsettled group.
	 *
	 * @param array $rules Rule indexes mapped to sets of excluded group IDs
	 * @param array $memberships Settled memberships keyed by group ID
	 * @param array $pending Unsettled groups keyed by group ID
	 * @return array The applicable rule indexes in 'applicable' and the unsettled group IDs as a set in 'waiting'
	 */
	private function applicable_rules($rules, $memberships, $pending)
	{
		$result = array('applicable' => array(), 'waiting' => array());
		foreach ($rules as $rule_index => $excluded)
		{
			if ($excluded && array_intersect_key($excluded, $memberships))
			{
				continue;
			}
			$waiting = $excluded ? array_intersect_key($excluded, $pending) : array();
			if ($waiting)
			{
				$result['waiting'] += $waiting;
			}
			else
			{
				$result['applicable'][] = $rule_index;
			}
		}
		return $result;
	}

	/**
	 * Helper function checks if a user's data is within
	 * an auto group rule condition's min/max range.
	 *
	 * @param int   $value      The value of the user's data field to check
	 * @param array $group_rule Data array for an auto group rule
	 * @return bool True if the user meets the condition, false otherwise
	 * @access protected
	 */
	protected function check_user_data($value, $group_rule)
	{
		return (null !== $value && $value >= $group_rule['autogroups_min_value']) &&
			(empty($group_rule['autogroups_max_value']) || ($value <= $group_rule['autogroups_max_value'])
		);
	}

	/**
	 * An array of user types to ignore when querying users
	 *
	 * @return array Array of user types
	 * @access protected
	 */
	protected function ignore_user_types()
	{
		return array(USER_INACTIVE, USER_IGNORE);
	}

	/**
	 * Helper to convert days into a timestamp
	 *
	 * @param int $value Number of days
	 * @return int Timestamp
	 * @access protected
	 */
	protected function days_to_timestamp($value)
	{
		return (int) strtotime((int) $value . ' days ago');
	}

	/**
	 * Helper to convert a timestamp into days
	 *
	 * @param int $value Timestamp
	 * @return int|null Number of days or null if no value given
	 * @throws \Exception
	 * @access protected
	 */
	protected function timestamp_to_days($value)
	{
		if (!$value)
		{
			return null;
		}

		$now  = new \DateTime();
		$time = new \DateTime('@' . (int) $value);
		$diff = $now->diff($time);
		return (int) $diff->format('%a');
	}
}
