<?php
/**
 * EGroupware - IONOS Cloud API user(s) class
 *
 * @link https://www.egroupware.org
 * @author Ralf Becker <rb-AT-egroupware.org>
 * @package profitbricks
 * @copyright (c) 2017-23 by Ralf Becker <rb-AT-egroupware.org>
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\Profitbricks\Api\Cloud;

class User extends Base
{
	const BASE = 'um/users';
    const UNIQ_ATTR = 'email';

	protected string $firstname;
	protected string $lastname;
	protected string $email;
	protected string $password='not-available';
	protected bool $active=true;
	protected bool $administrator=false;
	protected bool $forceSecAuth;
	protected bool $secAuthActive;
	protected $entities;

	static protected array $properties = [
		'firstname' => 'string',
		'lastname'  => 'string',
		'email'     => 'string',
		'password'  => 'string',
		'administrator' => '?bool',
		'active'    => '?bool',
		/* not allowed for creating new users
		'forceSecAuth'  => '?bool',
		'secAuthActive' => '?bool',
        's3CanonicalUserId' => '?string',
		*/
	];
	static protected array $defaults = [
		'administrator' => false,
		'active'    => true,
	];

	/**
	 * Add a user
	 *
	 * @link https://api.ionos.com/docs/cloud/v6/#tag/User-management/operation/umUsersPost
	 * @param array $attrs
	 * @return static
	 * @throws \EGroupware\Api\Exception\NotFound
	 */
	public static function add(array $attrs): static
	{
		return parent::add($attrs);
	}

	/**
     * Get user by his UUID or email
     *
	 * @param string $id
	 * @param int $depth
	 * @return static
	 * @throws \EGroupware\Api\Exception\NotFound
	 */
    public static function get(string $id, int $depth=1): static
    {
        return parent::get($id, $depth);
    }

	/**
	 * List the groups the user is a member of, always asking explicitly, as $this->entities['groups'] is NOT reliable
	 *
	 * @link https://api.ionos.com/docs/cloud/v6/#tag/User-management/operation/umUsersGroupsGet
	 * @return array[] items with values for keys 'id' and 'properties' (with 'name', ...)
	 */
	public function listGroups() : array
	{
		return self::call(self::BASE."/$this->id/groups", ['depth' => 1]);
	}

	/**
	 * Check if the user is a member of the given group
	 *
	 * @param string $group group-name or -ID
	 * @return bool
	 */
	public function isMemberOf(string $group) : bool
	{
		foreach($this->listGroups() as $item)
		{
			if (($item['id'] ?? null) === $group || ($item['properties']['name'] ?? null) === $group)
			{
				return true;
			}
		}
		return false;
	}

	/**
	 * Add user to group
	 *
	 * Adding an existing member makes IONOS answer with "[VDC-0-24] Persistence error", so we ask for the groups explicitly first.
	 *
	 * @param $group group-name or -ID
	 * @return bool true added, false already a member
	 */
	public function addMembership($group)
	{
		if ($this->isMemberOf($group))
		{
			return false;
		}
		$group = Group::get($group);
		$group->addMember($this);
		return true;
	}

	/**
	 * Get s3 keys of the user
	 *
	 * @link https://api.ionos.com/docs/cloud/v6/#tag/User-S3-keys/operation/umUsersS3keysGet
	 * @return S3key[]
	 * @throws Api\Exception\NotFound
	 */
	public function getS3keys()
	{
		return $this->listS3keys() ?: [$this->addS3key()];
	}

	/**
	 * List the s3 keys of the user READ-ONLY, in contrast to getS3keys() this never creates a key
	 *
	 * The keys in $this->entities are NOT reliable (older keys are missing there), so we always ask for them explicitly.
	 *
	 * @return S3key[]
	 */
	public function listS3keys() : array
	{
		return array_map(static function(array $item)
		{
			return new S3key($item);
		}, self::call(self::BASE."/$this->id/s3keys", ['depth' => 1]));
	}

	/**
	 * Create a NEW s3 key for the user, the existing ones stay valid
	 *
	 * @link https://api.ionos.com/docs/cloud/v6/#tag/User-S3-keys/operation/umUsersS3keysPost
	 * @return S3key new key incl. secretKey
	 */
	public function addS3key() : S3key
	{
		return new S3key(self::call(self::BASE."/$this->id/s3keys", [], [], 'POST'));
	}

	/**
	 * Delete an s3 key of the user
	 *
	 * @link https://api.ionos.com/docs/cloud/v6/#tag/User-S3-keys/operation/umUsersS3keysDelete
	 * @param string $keyId ID of the key = access key ID
	 */
	public function deleteS3key(string $keyId)
	{
		self::call(self::BASE."/$this->id/s3keys/$keyId", [], [], 'DELETE');
	}

	/**
	 * Find the user owning an S3 key by its access-key-ID, by looking at all users (expensive, use only as fallback)
	 *
	 * @param string $accessKeyId
	 * @return ?static null if no user owns the key
	 */
	public static function byS3keyId(string $accessKeyId) : ?static
	{
		$limit = 50;
		$scanned = $keys = 0;
		for($offset = 0; ; $offset += $limit)
		{
			$items = self::call(static::BASE, ['depth' => 3, 'offset' => $offset, 'limit' => $limit], [], 'GET', '', 30.0);
			foreach($items as $item)
			{
				++$scanned;
				$user_keys = $item['entities']['s3Keys']['items'] ?? [];
				if (!$user_keys)
				{
					// keys are missing in the list of users, even if the user has some: ask for them (never creates a key)
					$user_keys = self::call(static::BASE.'/'.$item['id'].'/s3keys', ['depth' => 1], [], 'GET', '', 10.0);
				}
				foreach($user_keys as $key)
				{
					++$keys;
					if (($key['id'] ?? null) === $accessKeyId)
					{
						return new static($item);
					}
				}
			}
			if (count($items) < $limit)
			{
				error_log(__METHOD__."('$accessKeyId') NOT found among $scanned users with $keys S3 keys");
				return null;
			}
		}
	}
}