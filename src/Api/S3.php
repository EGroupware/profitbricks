<?php
/**
 * EGroupware - IONOS Cloud API - creating user and S3 credentials and buckets
 *
 * @link https://www.egroupware.org
 * @author Ralf Becker <rb-AT-egroupware.org>
 * @package profitbricks
 * @copyright (c) 2023 by Ralf Becker <rb-AT-egroupware.org>
 * @license https://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\Profitbricks\Api;

use EGroupware\Api;
use AsyncAws;

class S3
{
	/**
	 * Creating user and S3 credentials and buckets
	 *
	 * @param string $instance hostname of instance
	 * @param ?array &$user values for keys 'firstname', 'lastname', 'email', 'password', otherwise the following is derived from $instance
	 *  email: "s3@$instance", firstname: host-name, lastname: domain e.g. egroupware.de, password: random one generated
	 * @param ?string[] &$msgs
	 * @return array[] storage config array of array with values for keys 'endpoint', 'accessKeyId', 'accessKeySecret' and 'Bucket'
	 */
	static function create(string $instance, ?array $user=null, ?array &$msgs=null, string $group='S3customers')
	{
		if (!$user)
		{
			$parts = explode('.', $instance);
			$user = [
				'firstname' => array_shift($parts),
				'lastname'  => implode('.', $parts),
				'email'     => 's3@'.$instance,
			];
		}
		else
		{
			$user = array_intersect_key($user, array_flip(['firstname', 'lastname', 'email', 'password']));
		}
		if (empty($user['password']))
		{
			$user['password'] = Api\Auth::randomstring(20);
		}
		$msgs = [];
		try {
			$user = Cloud\User::get($user['email'], 3);
			$msgs[] = lang('User already exists.');
		}
		catch(Api\Exception\NotFound $e) {
			$user = Cloud\User::add([
					'administrator' => false,
					'active' => true,
				]+$user);
			$msgs[] = lang('User created.');
		}
		if (!$group) $group = 'S3customers';
		// addMembership() checks the membership itself, $user->entities['groups'] is not reliable and adding a member twice fails
		if ($user->addMembership($group))
		{
			$msgs[] = lang('User added to group "%1"', $group);
		}
		$key = current($user->getS3keys());
		$instanceShort = self::instanceShortcut($instance);
		$storages = [];
		$buckets = null;
		// AsyncAWS does NOT validate IONOS LocationConstraint / regions,
		// so we have to overwrite / alias the constraint class
		class_alias(AlwaysExists::class, 'AsyncAws\S3\Enum\BucketLocationConstraint');
		foreach([
	        'de' => 'https://s3-eu-central-1.ionoscloud.com',
	        'eu-central-2' => 'https://s3-eu-central-2.ionoscloud.com',
        ] as $region => $endpoint)
		{
			$s3 = new AsyncAws\S3\S3Client([
				'endpoint' => $endpoint,
				'accessKeyId' => $key->id,
				'accessKeySecret' => $key->secretKey,
				'region' => $region,
			]);
			if (!isset($buckets))
			{
				$request = $s3->listBuckets([]);
				$buckets = [];
				foreach ($request->getBuckets() as $bucket)
				{
					$buckets[] = $bucket->getName();
				}
			}
			$bucket = $instanceShort . (substr($region, -1) === '2' ? '2' : '');

			if (!in_array($bucket, $buckets))
			{
				$request = $s3->createBucket([
					'Bucket' => $bucket,
					'CreateBucketConfiguration' => [
						'LocationConstraint' => $region,
					],
					'@region' => $region,
				]);
				$request->resolve();
			}
			$storages[] = [
				'endpoint' => $endpoint,
				'accessKeyId' => $key->id,
				'accessKeySecret' => $key->secretKey,
				'Bucket' => $bucket,
			];
		}
		return $storages;
	}

	/**
	 * Rotate the S3 keys of an instance
	 *
	 * For each distinct IONOS S3 key used by the given storages: find the owning IONOS user, create a new key for it,
	 * check the new key works, let the caller store the new storage config ($store), and then delete the replaced key.
	 * If anything fails before the new config is stored, the new key is deleted again and the old one stays in use.
	 *
	 * @param string $instance hostname of instance
	 * @param array $s3_storages current storage config, array of array with keys 'endpoint', 'accessKeyId', 'accessKeySecret' and 'Bucket'
	 * @param ?string[] &$msgs messages about what was done, contain access-key-IDs, but never secrets
	 * @param bool $dry_run true: only report, do not change anything
	 * @param ?callable $store called with the new storage config (array) before the replaced keys are deleted,
	 *	if it returns false (all other return values are ignored), the replaced keys are NOT deleted, as something still uses them
	 * @return array[] new storage config, identical to $s3_storages if nothing was (or in dry-run would be) rotated
	 * @throws \Exception if the new key does not work or $store fails
	 */
	static function rotate(string $instance, array $s3_storages, ?array &$msgs=null, bool $dry_run=false, ?callable $store=null) : array
	{
		$msgs = [];
		$regions = [
			'https://s3-eu-central-1.ionoscloud.com' => 'de',
			'https://s3-eu-central-2.ionoscloud.com' => 'eu-central-2',
		];
		// storages grouped by their access-key-ID, only the IONOS ones
		$by_key = [];
		foreach($s3_storages as $n => $storage)
		{
			if (isset($regions[$storage['endpoint'] ?? '']) && !empty($storage['accessKeyId']))
			{
				$by_key[$storage['accessKeyId']][] = $n;
			}
		}
		if (!$by_key)
		{
			$msgs[] = 'no IONOS S3 storage, nothing to rotate';
			return $s3_storages;
		}
		$new_storages = $s3_storages;
		$keep_replaced = false;
		$replaced = [];	// old access-key-ID => user
		$created = [];	// new access-key-ID => user, to delete again on error
		try {
			foreach($by_key as $old_id => $indexes)
			{
				// the user is normally s3@$instance, but eg. after a change of the primary domain, the key belongs to an other user
				try {
					$user = Cloud\User::get('s3@'.$instance, 3);
					$keys = $user->listS3keys();	// read-only, getS3keys() would create a key, if the user has none
					error_log(__METHOD__."('$instance') user $user->email found with key(s) ".implode(',', array_map(static function($key)
					{
						return $key->id;
					}, $keys)).", looking for $old_id");
					$owns = array_filter($keys, static function($key) use ($old_id)
					{
						return $key->id === $old_id;
					});
					if (!$owns) $user = null;
				}
				catch (Api\Exception\NotFound $e) {
					// Cloud\Base::call() throws NotFound for any non 2xx status: only 404 / "no such user" means the user does not exist
					if ($e->getCode() >= 401)
					{
						throw $e;
					}
					error_log(__METHOD__."('$instance') no user s3@$instance: ".$e->getMessage());
					$user = null;
				}
				if (!$user && !($user = Cloud\User::byS3keyId($old_id)))
				{
					$msgs[] = "$old_id: owner of the key NOT found, not rotated";
					continue;
				}
				if ($dry_run)
				{
					$msgs[] = "$old_id: would be replaced by a new key of user $user->email";
					continue;
				}
				error_log(__METHOD__."('$instance') creating a new key for $user->email to replace $old_id");
				$new = $user->addS3key();
				$created[$new->id] = $user;
				error_log(__METHOD__."('$instance') created new key $new->id, checking it works");
				// a new key needs a moment before IONOS accepts it
				$storage = $s3_storages[$indexes[0]];
				self::checkKey($storage['endpoint'], $regions[$storage['endpoint']], $new->id, $new->secretKey);

				foreach($indexes as $n)
				{
					$new_storages[$n]['accessKeyId'] = $new->id;
					$new_storages[$n]['accessKeySecret'] = $new->secretKey;
				}
				$replaced[$old_id] = $user;
				$msgs[] = "$old_id -> $new->id (user $user->email)";
			}
			if ($replaced)
			{
				// bucket names and endpoints always come from the config of the instance and must NEVER change (eg. the bucket of
				// an instance can be named after a former primary domain), only the access key and secret are allowed to differ
				$strip = static function(array $storage)
				{
					return array_diff_key($storage, ['accessKeyId' => true, 'accessKeySecret' => true]);
				};
				if (array_map($strip, $new_storages) !== array_map($strip, $s3_storages))
				{
					throw new \LogicException("Refusing to rotate S3 keys of $instance: buckets / endpoints would change!");
				}
				if ($store)
				{
					$keep_replaced = $store($new_storages) === false;
					error_log(__METHOD__."('$instance') new config with ".implode(',', array_unique(array_column($new_storages, 'accessKeyId')))." stored");
				}
			}
		}
		catch (\Throwable $e)
		{
			// never leave unused new keys around, the old ones are still in use
			foreach($created as $id => $user)
			{
				try {
					$user->deleteS3key($id);
				}
				catch (\Throwable $e2) {
					error_log(__METHOD__."('$instance') failed to delete new key $id after error: ".$e2->getMessage());
				}
			}
			throw $e;
		}
		// the new config is stored, now delete the replaced keys
		foreach($replaced as $old_id => $user)
		{
			if ($keep_replaced)
			{
				$msgs[] = "$old_id NOT deleted, still in use";
				continue;
			}
			try {
				$user->deleteS3key($old_id);
				error_log(__METHOD__."('$instance') replaced key $old_id deleted");
				$msgs[] = "$old_id deleted";
			}
			catch (\Throwable $e) {
				$msgs[] = "$old_id: NOT deleted: ".$e->getMessage();
			}
		}
		return $replaced ? $new_storages : $s3_storages;
	}

	/**
	 * Check an S3 key works, by listing the buckets, retrying for up to about a minute, as new keys are not active immediately
	 *
	 * @param string $endpoint
	 * @param string $region
	 * @param string $accessKeyId
	 * @param string $accessKeySecret
	 * @throws \Exception if the key does not work
	 */
	protected static function checkKey(string $endpoint, string $region, string $accessKeyId, string $accessKeySecret)
	{
		// AsyncAWS does NOT validate IONOS LocationConstraint / regions,
		// so we have to overwrite / alias the constraint class
		if (!class_exists('AsyncAws\S3\Enum\BucketLocationConstraint', false))
		{
			class_alias(AlwaysExists::class, 'AsyncAws\S3\Enum\BucketLocationConstraint');
		}
		$s3 = new AsyncAws\S3\S3Client([
			'endpoint' => $endpoint,
			'accessKeyId' => $accessKeyId,
			'accessKeySecret' => $accessKeySecret,
			'region' => $region,
		]);
		for($try = 1; ; ++$try)
		{
			try {
				foreach($s3->listBuckets([])->getBuckets() as $bucket)
				{
					break;
				}
				return;
			}
			catch (\Throwable $e) {
				if ($try >= 20)
				{
					throw new \Exception("New S3 key $accessKeyId does not work: ".$e->getMessage());
				}
				sleep(3);
			}
		}
	}

	/**
	 * Generate a shortcut (without "."!) for a fully qualified instance-/host-name
	 *
	 * @param string $instance
	 * @return string
	 */
	static function instanceShortcut(string $instance) : string
	{
		return str_replace('.', '-',
			preg_replace('/^([^.]+)\.egroupware(-italia)?\.(.*)$/', '$1-$3', $instance));
	}

	/**
	 * Delete instance user incl. S3 buckets
	 *
	 * @param string $instance instance domain e.g. test.egroupware.de
	 * @param array $s3_storages configured s3 storages
	 * @throws Api\Exception\NotFound
	 */
	static function delete(string $instance, array $s3_storages=[], int $retry=2)
	{
		// the user is normally s3@$instance, but eg. after renaming an instance (or changing its primary domain) the key belongs to an other user
		$user = null;
		try {
			$user = Cloud\User::get('s3@'.$instance);
		}
		catch(Api\Exception\NotFound $e) {
			// Cloud\Base::call() throws NotFound for any non 2xx status: only 404 / "no such user" means the user does not exist
			if ($e->getCode() >= 401)
			{
				throw $e;
			}
		}
		if (($key_id = $s3_storages[0]['accessKeyId'] ?? null) &&
			(!$user || !array_filter($user->listS3keys(), static function($key) use ($key_id)
			{
				return $key->id === $key_id;
			})) && ($owner = Cloud\User::byS3keyId($key_id)))
		{
			error_log(__METHOD__."('$instance') key $key_id belongs to user $owner->email");
			$user = $owner;
		}
		if (!$user)
		{
			throw new Api\Exception\NotFound("IONOS user s3@$instance NOT found");
		}

		// AsyncAWS does NOT validate IONOS LocationConstraint / regions,
		// so we have to overwrite / alias the constraint class
		if (!class_exists('AsyncAws\S3\Enum\BucketLocationConstraint', false))
		{
			class_alias(AlwaysExists::class, 'AsyncAws\S3\Enum\BucketLocationConstraint');
		}

		// explicitly delete first two buckets (not 3rd user supplied one!)
		foreach(array_slice($s3_storages, 0, 2) as $storage)
		{
			unset($file);
			foreach([
		        'de' => 'https://s3-eu-central-1.ionoscloud.com',
		        'eu-central-2' => 'https://s3-eu-central-2.ionoscloud.com',
	        ] as $region => $endpoint)
			{
				if ($storage['endpoint'] === $endpoint)
				{
					$s3 = new AsyncAws\S3\S3Client([
						'endpoint' => $endpoint,
						'accessKeyId' => $storage['accessKeyId'],
						'accessKeySecret' => $storage['accessKeySecret'],
						'region' => $region,
					]);
					try {
						// delete all objects, versions and unfinished uploads and check the bucket is really empty, before deleting it
						self::emptyBucket($s3, $storage['Bucket']);
						$s3->deleteBucket([
							'Bucket' => $storage['Bucket'],
						])->resolve();
					}
					catch(\Exception $e)
					{
						// ignore if bucket has already been deleted / does not exist
						if ($e->getCode() !== 404)
						{
							// we also sometimes get 409 BucketNotEmpty, even if we iterate over all files, to let's retry
							if ($retry > 0)
							{
								sleep(1);
								return self::delete($instance, $s3_storages, $retry-1);
							}
							$e->detail = method_exists($e, 'getAwsMessage') ? $e->getAwsMessage().' ('.$e->getAwsCode().')' : $e->getMessage();
							throw $e;
						}
					}
				}
			}
		}

		// the user must NOT own any bucket any more: without the user (and its key) they can not be deleted and keep costing money
		self::assertNoBuckets($user);

		// finally delete the user
		$user->delete();
	}

	/**
	 * Check the given user does not own any bucket, using its own key, in both regions
	 *
	 * @param Cloud\User $user
	 * @throws \Exception if the user still owns buckets or if that can not be checked
	 */
	protected static function assertNoBuckets(Cloud\User $user) : void
	{
		$keys = $user->listS3keys();
		if (!$keys)
		{
			return;	// without a key there is no way to list or delete buckets
		}
		$key = $keys[0];
		if (!class_exists('AsyncAws\S3\Enum\BucketLocationConstraint', false))
		{
			class_alias(AlwaysExists::class, 'AsyncAws\S3\Enum\BucketLocationConstraint');
		}
		$buckets = [];
		foreach([
			'de' => 'https://s3-eu-central-1.ionoscloud.com',
			'eu-central-2' => 'https://s3-eu-central-2.ionoscloud.com',
		] as $region => $endpoint)
		{
			$s3 = new AsyncAws\S3\S3Client([
				'endpoint' => $endpoint,
				'accessKeyId' => $key->id,
				'accessKeySecret' => $key->secretKey,
				'region' => $region,
			]);
			foreach($s3->listBuckets([])->getBuckets() as $bucket)
			{
				$buckets[$bucket->getName()] = true;
			}
		}
		if ($buckets)
		{
			throw new \Exception("Refusing to delete user $user->email, as it still owns bucket(s) ".implode(', ', array_keys($buckets)).
				': delete them first, they can not be deleted after the user is gone and keep costing money!');
		}
	}

	/**
	 * Delete everything in a bucket: objects, versions, delete-markers and unfinished multipart uploads, and check it is really empty
	 *
	 * A bucket can only be deleted if all of these are gone (409 BucketNotEmpty otherwise), ListObjectsV2 shows only the current objects.
	 * DeleteObjects answers 200 even if single objects could not be deleted, so we check the errors in the answer and finally
	 * ask for remaining objects, instead of just trying to delete the bucket.
	 *
	 * @param AsyncAws\S3\S3Client $s3
	 * @param string $bucket
	 * @throws \Exception if the bucket could not be emptied, with the first errors in the message
	 */
	protected static function emptyBucket(AsyncAws\S3\S3Client $s3, string $bucket) : void
	{
		$errors = [];
		$deleted = false;
		$delete = static function(array $objects) use ($s3, $bucket, &$errors, &$deleted)
		{
			$result = $s3->deleteObjects(['Bucket' => $bucket, 'Delete' => ['Objects' => $objects]]);
			$result->resolve();
			foreach($result->getErrors() as $error)
			{
				$errors[] = $error->getKey().': '.$error->getCode().' '.$error->getMessage();
			}
			$deleted = true;
		};
		// the current objects
		$objects = [];
		/** @var $file AwsObject */
		foreach($s3->listObjectsV2(['Bucket' => $bucket])->getIterator() as $file)
		{
			$objects[] = ['Key' => $file->getKey()];
			if (count($objects) === 1000)
			{
				$delete($objects);
				$objects = [];
			}
		}
		if ($objects)
		{
			$delete($objects);
		}
		// versions, delete-markers and unfinished multipart uploads
		$deleted = self::deleteVersionsAndUploads($s3, $bucket, $delete) || $deleted;
		// if we have just deleted something, give it a little time, otherwise we get a 409 BucketNotEmpty
		if ($deleted)
		{
			sleep(1);
		}
		// is there still something?
		foreach($s3->listObjectsV2(['Bucket' => $bucket, 'MaxKeys' => 1])->getContents(true) as $file)
		{
			$errors[] = 'object '.$file->getKey().' still exists';
		}
		if ($errors)
		{
			throw new \Exception("Failed to empty bucket '$bucket': ".count($errors)." error(s), eg. ".implode('; ', array_slice($errors, 0, 3)));
		}
	}

	/**
	 * Delete all versions and delete-markers (of versioned buckets) and abort unfinished multipart uploads of a bucket
	 *
	 * Errors listing them (eg. a server not supporting it) are only logged, the final check of emptyBucket() gives the real answer.
	 *
	 * @param AsyncAws\S3\S3Client $s3
	 * @param string $bucket
	 * @param callable $delete called with arrays of objects with keys 'Key' and 'VersionId' to delete, checks the result for errors
	 * @return bool true if something was deleted
	 */
	protected static function deleteVersionsAndUploads(AsyncAws\S3\S3Client $s3, string $bucket, callable $delete) : bool
	{
		$deleted = false;
		try {
			foreach(['getVersions', 'getDeleteMarkers'] as $method)
			{
				$objects = [];
				foreach($s3->listObjectVersions(['Bucket' => $bucket])->$method() as $item)
				{
					$objects[] = array_filter(['Key' => $item->getKey(), 'VersionId' => $item->getVersionId()]);
					if (count($objects) === 1000)
					{
						$delete($objects);
						$objects = [];
						$deleted = true;
					}
				}
				if ($objects)
				{
					$delete($objects);
					$deleted = true;
				}
			}
		}
		catch (\Throwable $e) {
			error_log(__METHOD__."('$bucket') deleting versions failed: ".$e->getMessage());
		}
		try {
			foreach($s3->listMultipartUploads(['Bucket' => $bucket])->getUploads() as $upload)
			{
				$s3->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $upload->getKey(), 'UploadId' => $upload->getUploadId()])->resolve();
				$deleted = true;
			}
		}
		catch (\Throwable $e) {
			error_log(__METHOD__."('$bucket') aborting multipart uploads failed: ".$e->getMessage());
		}
		return $deleted;
	}

	static function list(array $storage, ?string $start_after=null, int $rows=100)
	{
		// AsyncAWS does NOT validate IONOS LocationConstraint / regions,
		// so we have to overwrite / alias the constraint class
		class_alias(AlwaysExists::class, 'AsyncAws\S3\Enum\BucketLocationConstraint');
		foreach([
	        'de' => 'https://s3-eu-central-1.ionoscloud.com',
	        'eu-central-2' => 'https://s3-eu-central-2.ionoscloud.com',
        ] as $region => $endpoint)
		{
			if ($storage['endpoint'] === $endpoint)
			{
				$s3 = new AsyncAws\S3\S3Client([
					'endpoint' => $endpoint,
					'accessKeyId' => $storage['accessKeyId'],
					'accessKeySecret' => $storage['accessKeySecret'],
					'region' => $region,
				]);
				$objects = [];
				$request = $s3->listObjectsV2(array_filter([
					'Bucket' => $storage['Bucket'],
					'StartAfter' => $start_after,
					'MaxKeys' => $rows,
				]));
				/** @var $file AwsObject */
				foreach ($request->getIterator() as $file)
				{
					$objects[] = [
						'Key' => $file->getKey(),
						'Size' => $file->getSize(),
						'LastModified' => $file->getLastModified(),
					];
					if (count($objects) >= $rows) break;
				}
				return $objects;
			}
		}
	}
}

/**
 * Class with static method exists, always returning true
 */
class AlwaysExists
{
	static function exists($v)
	{
		return true;
	}
}