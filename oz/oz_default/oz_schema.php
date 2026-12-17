<?php

/**
 * Copyright (c) 2017-present, Emile Silas Sare
 *
 * This file is part of OZone package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

use Gobl\DBAL\Builders\NamespaceBuilder;
use Gobl\DBAL\Builders\TableBuilder;
use Gobl\DBAL\MigrationMode;
use OZONE\Core\Auth\AuthUsersRepository;
use OZONE\Core\Auth\Enums\AuthorizationState;
use OZONE\Core\Columns\Types\TypeCC2;
use OZONE\Core\Columns\Types\TypeUsername;
use OZONE\Core\Columns\PersonalData;
use OZONE\Core\Columns\TypeUtils;
use OZONE\Core\Domains\Enums\CertificateHolder;
use OZONE\Core\Domains\Enums\CertificateState;
use OZONE\Core\Domains\Enums\DomainActor;
use OZONE\Core\Domains\Enums\DomainReach;
use OZONE\Core\Domains\Enums\ReminderRecipients;
use OZONE\Core\FS\Enums\FileKind;
use OZONE\Core\FS\Enums\FileScanState;
use OZONE\Core\Messaging\Enums\MessageStatus;
use OZONE\Core\Queue\JobState;
use OZONE\Core\Queue\Queue;
use OZONE\Core\Roles\RolesUtils;
use OZONE\Core\Utils\JSONResult;

return static function (NamespaceBuilder $ns): void {
	// The default auth user table: a project whose auth users are all of its own tables leaves it
	// out (`OZ_AUTH_USER_DEFAULT_TABLE`).
	if (AuthUsersRepository::hasDefaultTable()) {
		$ns->table('oz_users', static function (TableBuilder $tb): void {
			$tb->plural('oz_users')
				->singular('oz_user')
				->columnPrefix('user')
				->morphType(AuthUsersRepository::DEFAULT_AUTH_USER_TYPE)
				->meta('api.doc.description', 'The default auth user table, storing credentials, profile info, and status.');

			AuthUsersRepository::makeAuthUserTable($tb);
		});
	}

	// this table is for storing the usernames for all auth users type
	// it's ensure uniqueness of usernames across all auth user types
	// so we can easily check for username availability and also to be able
	// to find the auth user of a given username
	$ns->table('oz_usernames', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_usernames')
			->singular('oz_username')
			->columnPrefix('username')
			->morphType('username')
			->meta('api.doc.description', 'A mapping of unique usernames to their corresponding auth user identifiers for global username management.');

		// columns
		$tb->column('name', new TypeUsername())
			->setMetaKey('field.label', 'Username')
			->setMetaKey(PersonalData::META, PersonalData::NAME->value)
			->setMetaKey('api.doc.description', 'The unique username of the auth user');

		// which auth user is this username for
		$tb->morph('user', TypeUtils::morphAnyId(), null, true);

		$tb->softDeletable();
		$tb->timestamps();

		// constraints
		$tb->primary('name');
	});

	$ns->table('oz_countries', static function (TableBuilder $tb): void {
		$tb->plural('oz_countries')
			->singular('oz_country')
			->columnPrefix('country')
			->morphType('country')
			->meta('api.doc.description', 'A country entry with its calling code, names, and validity status.');

		// columns
		$tb->column('cc2', new TypeCC2()->check(false))
			->setMetaKey('field.label', 'Country Code')
			->setMetaKey('api.doc.description', 'The ISO 3166-1 alpha-2 country code (e.g. FR, US).');

		$tb->string('calling_code')->max(6)
			->setMetaKey('field.label', 'Calling Code')
			->setMetaKey('api.doc.description', 'The international phone calling code (e.g. +33, +1).');

		$tb->string('name')->max(255)
			->setMetaKey('field.label', 'Name')
			->setMetaKey('api.doc.description', 'The localized display name of the country.');

		$tb->string('name_real')->max(255)
			->setMetaKey('field.label', 'Real Name')
			->setMetaKey('api.doc.description', 'The official/native name of the country.');

		$tb->map('data')->default([])
			->setMetaKey('field.label', 'Data')
			->setMetaKey('api.doc.description', 'Additional structured data for the country.');

		$tb->bool('is_valid')->default(true)
			->setMetaKey('field.label', 'Is Valid')
			->setMetaKey('api.doc.description', 'Whether the country entry is active and usable.');

		$tb->timestamps();
		$tb->softDeletable();

		// constraints
		$tb->primary('cc2');
	});

	$ns->table('oz_files', static function (TableBuilder $tb): void {
		$tb->plural('oz_files')
			->singular('oz_file')
			->columnPrefix('file')
			->morphType('file')
			->meta('api.doc.description', 'An uploaded file with its storage reference, MIME type, and ownership info.');

		// columns
		$tb->id();

		$tb->string('key')->min(8)->max(128)
			->setMetaKey('field.label', 'Key')
			->setMetaKey('api.doc.description', 'The unique file key used for access control.');

		$tb->string('ref')->min(1)->max(255)
			->setMetaKey('field.label', 'Storage Ref')
			->setMetaKey('api.doc.description', 'The storage-layer reference/path of the file.');

		$tb->string('storage')->min(1)->max(128)
			->setMetaKey('field.label', 'Storage')
			->setMetaKey('api.doc.description', 'The storage driver name where this file is stored.');

		$tb->int('size')->unsigned()
			->setMetaKey('field.label', 'Size')
			->setMetaKey('api.doc.description', 'The file size in bytes.');

		$tb->enum('kind', FileKind::class)
			->setMetaKey('field.label', 'Kind')
			->setMetaKey('api.doc.description', 'The file classification (e.g. image, video, audio, document).');

		$tb->string('mime')->max(60)
			->setMetaKey('field.label', 'MIME Type')
			->setMetaKey('api.doc.description', 'The MIME type of the file (e.g. image/jpeg).');

		$tb->string('extension')->max(20)
			->setMetaKey('field.label', 'Extension')
			->setMetaKey('api.doc.description', 'The file extension without the leading dot (e.g. jpg, pdf).');

		$tb->string('name')->max(100)->truncate()
			->setMetaKey('field.label', 'Name')
			->setMetaKey('api.doc.description', 'The sanitized public display name of the file.');

		$tb->string('real_name')->max(100)->truncate()
			->setMetaKey('field.label', 'Real Name')
			->setMetaKey('api.doc.description', 'The original filename as uploaded by the client.');

		// which auth user uploaded this file, if any
		$tb->morph('uploader', TypeUtils::morphAnyId(), null, true);

		// to which entity is this file attached to, if any (e.g. a post, a comment, a profile etc...)
		// this not necessarily the owner of the file but just an entity this file is related to or used for
		$tb->morph('for', TypeUtils::morphAnyId(), null, true);

		// this file is used for what
		// ex: asset, avatar, profile_pic, post_image, post_video, post_audio, post_file, post_attachment etc...
		$tb->string('for_label')->max(64)->default('asset')
			->setMetaKey('field.label', 'For Label')
			->setMetaKey('api.doc.description', 'Describes the intended purpose of this file (e.g. avatar, post_image).');

		$tb->map('data')->default([])
			->setMetaKey('field.label', 'Data')
			->setMetaKey('api.doc.description', 'Additional structured metadata for the file.');

		$tb->bool('is_valid')->default(true)
			->setMetaKey('field.label', 'Is Valid')
			->setMetaKey('api.doc.description', 'Whether the file is active and accessible.');

		$tb->enum('scan_state', FileScanState::class)->default(FileScanState::UNSCANNED)
			->setMetaKey('field.label', 'Scan State')
			->setMetaKey('api.doc.description', 'The virus scan state of the file content (see oz.files.scan).');

		$tb->timestamps();
		$tb->softDeletable();

		// constraints
		$tb->collectFk(static function (TableBuilder $tb): void {
			$tb->foreign('clone_id', 'oz_files', 'id', true)
				->onUpdateCascade()
				->onDeleteSetNull();
			$tb->foreign('source_id', 'oz_files', 'id', true)
				->onUpdateCascade()
				->onDeleteSetNull();
		});

		// relations
		$tb->collectRelation(static function (TableBuilder $tb): void {
			$tb->hasMany('clones')->from('oz_files')->usingColumns([
				'id' => 'clone_id',
			]);

			$tb->belongsTo('cloned_from')
				->from('oz_files')
				->usingColumns([
					'clone_id' => 'id',
				]);

			$tb->belongsTo('source')
				->from('oz_files')
				->usingColumns([
					'source_id' => 'id',
				]);
		});
	});

	// START OF TABLES THAT SHOULD BE KEPT PRIVATE

	$ns->table('oz_roles', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_roles')
			->singular('oz_role')
			->columnPrefix('role')
			->meta('api.doc.description', 'A role assignment linking an owner entity to a specific role.');

		// columns
		$tb->id();

		$tb->morph('owner', TypeUtils::morphAnyId());

		$tb->enum('role', RolesUtils::getRoleEnumClass())
			->setMetaKey('field.label', 'Role')
			->setMetaKey('api.doc.description', 'The role value assigned to this owner.');

		$tb->map('data')->default([])
			->setMetaKey('field.label', 'Data')
			->setMetaKey('api.doc.description', 'Additional structured data for this role assignment.');

		$tb->bool('is_valid')->default(true)
			->setMetaKey('field.label', 'Is Valid')
			->setMetaKey('api.doc.description', 'Whether this role assignment is currently active.');

		$tb->timestamps();
		$tb->softDeletable();

		// constraints

		$tb->collectIndex(static function (TableBuilder $tb): void {
			$tb->unique('owner_id', 'owner_type', 'role');
		});
	});

	// What a role may do: an access right granted or refused to every auth user holding the role. A
	// user's own rights override their roles' (`AccessRights::of()`).
	$ns->table('oz_role_rights', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_role_rights')
			->singular('oz_role_right')
			->columnPrefix('role_right')
			->meta('api.doc.description', 'An access right a role is given or refused.');

		$tb->id();

		$tb->enum('role', RolesUtils::getRoleEnumClass())
			->setMetaKey('field.label', 'Role')
			->setMetaKey('api.doc.description', 'The role the right is for.');

		$tb->string('action')->max(255)
			->setMetaKey('field.label', 'Action')
			->setMetaKey('api.doc.description', 'The access right: a registered atomic action, or a wildcard (`posts.*`).');

		$tb->bool('allowed')->default(true)
			->setMetaKey('field.label', 'Allowed')
			->setMetaKey('api.doc.description', 'Whether the role is given the right, or refused it.');

		$tb->timestamps();

		$tb->collectIndex(static function (TableBuilder $tb): void {
			$tb->unique('role', 'action');
		});
	});

	$ns->table('oz_jobs', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_jobs')
			->singular('oz_job')
			->columnPrefix('job')
			->meta('api.doc.description', 'A background job queued for async processing with retry and state tracking.');

		// columns
		$tb->id();

		$tb->string('ref')->min(32)->max(128)
			->setMetaKey('field.label', 'Reference')
			->setMetaKey('api.doc.description', 'A unique reference string identifying this job instance.');

		$tb->enum('state', JobState::class)->default(JobState::PENDING)
			->setMetaKey('field.label', 'State')
			->setMetaKey('api.doc.description', 'The current execution state of the job (pending, running, done, failed).');

		$tb->string('queue')->min(1)->max(128)->default(Queue::DEFAULT)
			->setMetaKey('field.label', 'Queue')
			->setMetaKey('api.doc.description', 'The queue channel this job belongs to.');

		$tb->string('name')->min(1)->max(128)
			->setMetaKey('field.label', 'Name')
			->setMetaKey('api.doc.description', 'A human-readable name for this job.');

		$tb->string('worker')->min(1)->max(128)
			->setMetaKey('field.label', 'Worker')
			->setMetaKey('api.doc.description', 'The fully qualified class name of the worker that processes this job.');

		$tb->int('priority')->unsigned()->default(0)
			->setMetaKey('field.label', 'Priority')
			->setMetaKey('api.doc.description', 'The job processing priority; higher values run first.');

		$tb->int('try_count')->unsigned()->default(0)
			->setMetaKey('field.label', 'Try Count')
			->setMetaKey('api.doc.description', 'The number of times this job has been attempted so far.');

		$tb->int('retry_max')->unsigned()->default(3)
			->setMetaKey('field.label', 'Max Retries')
			->setMetaKey('api.doc.description', 'The maximum number of retry attempts allowed before marking as failed.');

		$tb->int('retry_delay')->unsigned()->default(180 /* 3 minutes */)
			->setMetaKey('field.label', 'Retry Delay')
			->setMetaKey('api.doc.description', 'The delay in seconds between retry attempts.');

		$tb->map('payload')->default([])
			->setMetaKey('field.label', 'Payload')
			->setMetaKey('api.doc.description', 'The input data passed to the worker when the job runs.');

		$tb->jsonOf('result', JSONResult::class)->default([])
			->setMetaKey('field.label', 'Result')
			->setMetaKey('api.doc.description', 'The output produced by the worker after the job completes.');

		$tb->bool('locked')->default(false)
			->setMetaKey('field.label', 'Is Locked')
			->setMetaKey('api.doc.description', 'Whether the job is currently locked by a running worker process.');

		$tb->timestamp('started_at')->microseconds()->nullable()
			->setMetaKey('field.label', 'Started At')
			->setMetaKey('api.doc.description', 'The timestamp when job execution began.');

		$tb->timestamp('ended_at')->microseconds()->nullable()
			->setMetaKey('field.label', 'Ended At')
			->setMetaKey('api.doc.description', 'The timestamp when job execution ended (success or failure).');

		$tb->int('run_after')->unsigned()->nullable()
			->setMetaKey('field.label', 'Run After')
			->setMetaKey('api.doc.description', 'Unix timestamp before which the job must not be picked up (enforces retry delay).');

		$tb->map('chain')->default([])
			->setMetaKey('field.label', 'Chain')
			->setMetaKey('api.doc.description', 'Ordered list of serialized job specs to dispatch after this job completes successfully.');

		$tb->string('member')->max(128)->nullable()
			->setMetaKey('field.label', 'Member')
			->setMetaKey('api.doc.description', 'The key of the batch member this job works for: its first job, a chained or a follow-up one.');

		$tb->collectFk(static function (TableBuilder $tb): void {
			$tb->foreign('batch_id', 'oz_job_batches', 'id', true)
				->onUpdateCascade()
				->onDeleteSetNull();

			$tb->useColumn('batch_id')
				->setMetaKey('field.label', 'Batch ID')
				->setMetaKey('api.doc.description', 'The ID of the batch this job belongs to, if any.');
		});

		$tb->collectIndex(static function (TableBuilder $tb): void {
			$tb->unique('ref');
		});
		$tb->timestamps();
	});

	$ns->table('oz_job_batches', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_job_batches')
			->singular('oz_job_batch')
			->columnPrefix('batch')
			->meta('api.doc.description', 'A batch grouping multiple jobs that tracks collective completion.');

		$tb->id();

		$tb->string('name')->max(255)->nullable()
			->setMetaKey('field.label', 'Name')
			->setMetaKey('api.doc.description', 'An optional human-readable name for this batch.');

		$tb->timestamp('finished_at')->nullable()
			->setMetaKey('field.label', 'Finished At')
			->setMetaKey('api.doc.description', 'The timestamp when all jobs in this batch reached a terminal state.');

		$tb->int('concurrency')->unsigned()->nullable()
			->setMetaKey('field.label', 'Concurrency')
			->setMetaKey('api.doc.description', 'At most this many members running at once; null starts them all at once.');

		$tb->list('members')->default([])
			->setMetaKey('field.label', 'Members')
			->setMetaKey('api.doc.description', 'The members of a batch with a concurrency, in order: each a key, a worker and its payload.');

		$tb->int('start_count')->unsigned()->default(0)
			->setMetaKey('field.label', 'Start Count')
			->setMetaKey('api.doc.description', 'How many of the members have been started, in order.');

		$tb->string('queue')->min(1)->max(128)->default(Queue::DEFAULT)
			->setMetaKey('field.label', 'Queue')
			->setMetaKey('api.doc.description', 'The queue the members are dispatched to.');

		$tb->string('store')->min(1)->max(128)->default(Queue::DEFAULT_STORE)
			->setMetaKey('field.label', 'Store')
			->setMetaKey('api.doc.description', 'The job store the members are dispatched to.');

		$tb->string('dispatcher')->max(255)->nullable()
			->setMetaKey('field.label', 'Dispatcher')
			->setMetaKey('api.doc.description', 'The class that writes the jobs of this batch; null writes them to the store.');

		$tb->int('lock_until')->unsigned()->nullable()
			->setMetaKey('field.label', 'Lock Until')
			->setMetaKey('api.doc.description', 'Until when one process is starting the next members; null when none is.');

		$tb->bool('refill')->default(false)
			->setMetaKey('field.label', 'Refill')
			->setMetaKey('api.doc.description', 'Whether a member settled while another process was starting members, so it looks again.');

		$tb->string('parent_member')->max(128)->nullable()
			->setMetaKey('field.label', 'Parent Member')
			->setMetaKey('api.doc.description', 'The member of the parent batch this batch is part of the work of; the member settles only once this batch has finished.');

		$tb->int('depth')->unsigned()->default(0)
			->setMetaKey('field.label', 'Depth')
			->setMetaKey('api.doc.description', 'How many batches this one is nested in: 0 for a batch with no parent.');

		$tb->collectFk(static function (TableBuilder $tb): void {
			$tb->foreign('parent_id', 'oz_job_batches', 'id', true)
				->onUpdateCascade()
				->onDeleteSetNull();

			$tb->useColumn('parent_id')
				->setMetaKey('field.label', 'Parent ID')
				->setMetaKey('api.doc.description', 'The batch whose member this batch is part of the work of, if any.');
		});

		$tb->timestamps();
	});

	$ns->table('oz_messages', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_messages')
			->singular('oz_message')
			->columnPrefix('msg')
			->meta('api.doc.description', 'A message sent on one channel to one destination, and what happened to it.');

		$tb->id();

		$tb->string('channel')->min(1)->max(32)
			->setMetaKey('field.label', 'Channel')
			->setMetaKey('api.doc.description', 'The channel of the message (mail, sms, notification, or one a project declares).');

		$tb->enum('status', MessageStatus::class)->default(MessageStatus::QUEUED)
			->setMetaKey('field.label', 'Status')
			->setMetaKey('api.doc.description', 'What happened to the message: queued, sent, failed or skipped.');

		$tb->string('template')->min(1)->max(128)
			->setMetaKey('field.label', 'Template')
			->setMetaKey('api.doc.description', 'The template the message is rendered from.');

		// Copied when the message is recorded: a user who changes their address later has not changed
		// where this one went.
		$tb->string('destination')->max(255)->default('')
			->setMetaKey('field.label', 'Destination')
			->setMetaKey(PersonalData::META, PersonalData::CONTACT->value)
			->setMetaKey('api.doc.description', 'Where the message goes: an email address, a phone number, a device.');

		$tb->string('locale')->max(16)->nullable()
			->setMetaKey('field.label', 'Locale')
			->setMetaKey('api.doc.description', 'The language the message is rendered in.');

		$tb->string('once_key')->max(128)->nullable()
			->setMetaKey('field.label', 'Once Key')
			->setMetaKey('api.doc.description', 'What the message is about, when it is sent once only for it.');

		$tb->string('ref')->max(128)->nullable()
			->setMetaKey('field.label', 'Reference')
			->setMetaKey('api.doc.description', 'The send it belongs to, as its sender names it.');

		$tb->string('job_ref')->max(128)->nullable()
			->setMetaKey('field.label', 'Job Reference')
			->setMetaKey('api.doc.description', 'The queue job delivering the message, when it is delivered in one.');

		$tb->int('attempts')->unsigned()->default(0)
			->setMetaKey('field.label', 'Attempts')
			->setMetaKey('api.doc.description', 'How many times delivery was attempted.');

		$tb->string('last_error')->max(512)->nullable()
			->setMetaKey('field.label', 'Last Error')
			->setMetaKey('api.doc.description', 'Why the last attempt failed, or why the message was skipped.');

		$tb->timestamp('sent_at')->nullable()
			->setMetaKey('field.label', 'Sent At')
			->setMetaKey('api.doc.description', 'When the transport accepted the message.');

		$tb->collectIndex(static function (TableBuilder $tb): void {
			// Sent once: a second record of the same template, about the same thing, on the same channel
			// is refused by the database, whoever sends it.
			$tb->unique('channel', 'template', 'once_key');
			$tb->index(['status', 'created_at']);
			$tb->index(['ref']);
		});

		$tb->timestamps();
	});

	$ns->table('oz_sessions', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_sessions')
			->singular('oz_session')
			->columnPrefix('session')
			->meta('api.doc.description', 'An active user session with expiry and ownership info.');

		// columns
		$tb->string('id')->min(6)->max(128)
			->setMetaKey('field.label', 'Session ID')
			->setMetaKey('api.doc.description', 'The unique session identifier stored in the cookie.');

		$tb->morph('owner', TypeUtils::morphAnyId(), null, true);

		$tb->string('request_source_key')->min(6)->max(250)->truncate()
			->setMetaKey('field.label', 'Request Source Key')
			->setMetaKey('api.doc.description', 'A fingerprint of the client environment used to detect session hijacking.');

		$tb->timestamp('expire_at')
			->setMetaKey('field.label', 'Expires At')
			->setMetaKey('api.doc.description', 'The timestamp after which this session is considered expired.');
		$tb->useColumn('expire_at')->oldName('expire');

		$tb->timestamp('last_seen_at')
			->setMetaKey('field.label', 'Last Seen At')
			->setMetaKey('api.doc.description', 'The timestamp of the most recent activity for this session.');
		$tb->useColumn('last_seen_at')->oldName('last_seen');

		// Several requests of one client hold this document at once, each owning part of it: it is
		// written by the paths a request changed, never whole, so no request undoes another's keys.
		$tb->map('data')->patchOnly()->default([])
			->setMetaKey('field.label', 'Data')
			->setMetaKey('api.doc.description', 'Arbitrary session data stored server-side.');

		$tb->bool('is_valid')->default(true)
			->setMetaKey('field.label', 'Is Valid')
			->setMetaKey('api.doc.description', 'Whether this session is still valid and usable.');

		// What its owner is shown of it among their sessions, written once when it is kept.
		$tb->string('user_agent')->max(255)->truncate()->nullable()
			->setMetaKey('field.label', 'User Agent')
			->setMetaKey('api.doc.description', 'The User-Agent of the request that opened it.');

		$tb->string('ip')->max(45)->nullable()
			->setMetaKey('field.label', 'IP')
			->setMetaKey('api.doc.description', 'The address of the request that opened it, as it reached the server.');

		$tb->timestamps();

		// constraints
		$tb->primary('id');
	});

	$ns->table('oz_db_stores', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_db_stores')
			->singular('oz_db_store')
			->columnPrefix('store')
			->meta('api.doc.description', 'A key-value store entry used for persistent framework-level data (e.g. cache, settings).');

		// columns
		$tb->id();

		$tb->string('group')->min(1)->max(128)
			->setMetaKey('field.label', 'Group')
			->setMetaKey('api.doc.description', 'The namespace or group this store entry belongs to.');

		$tb->string('key')->min(32)->max(128)
			->setMetaKey('field.label', 'Key')
			->setMetaKey('api.doc.description', 'The unique key within the group identifying this entry.');

		$tb->string('value')->nullable()
			->setMetaKey('field.label', 'Value')
			->setMetaKey('api.doc.description', 'The stored value for this key (may be null).');

		$tb->timestamp('expire_at')->nullable()
			->setMetaKey('field.label', 'Expires At')
			->setMetaKey('api.doc.description', 'The timestamp after which this store entry is considered expired, should no longer be used and garbage collected.');

		$tb->string('label')->max(255)
			->setMetaKey('field.label', 'Label')
			->setMetaKey('api.doc.description', 'A human-readable label describing this store entry.');

		// The write that put the value there, as microseconds since the epoch: the entry's version
		// and the cursor of a client reading what changed. One column for both because it is one
		// fact -- when this entry last changed -- and a conditional write ("only if it is still
		// the value I read") compares it in the WHERE of a single statement.
		$tb->bigint('version')->unsigned()->default(0)
			->setMetaKey('field.label', 'Version')
			->setMetaKey('api.doc.description', 'When this entry was last written, in microseconds since the epoch: its version, and what a client reads changes since.');

		$tb->map('data')->default([])
			->setMetaKey('field.label', 'Data')
			->setMetaKey('api.doc.description', 'Additional structured metadata for this entry.');

		$tb->timestamps();
		$tb->softDeletable();

		// constraints
		$tb->collectIndex(static function (TableBuilder $tb): void {
			$tb->unique('group', 'key');
		});
	});

	$ns->table('oz_revisions', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_revisions')
			->singular('oz_revision')
			->columnPrefix('revision')
			->meta('api.doc.description', 'A revision of a resource: what it was, who wrote it, and when.');

		// columns
		$tb->id();

		$tb->string('namespace')->min(1)->max(60)
			->setMetaKey('field.label', 'Namespace')
			->setMetaKey('api.doc.description', 'The set of resources this revision belongs to, named by its owner.');

		$tb->string('key')->min(1)->max(255)
			->setMetaKey('field.label', 'Key')
			->setMetaKey('api.doc.description', 'The resource this is a revision of, within its namespace.');

		$tb->int('number')->unsigned()->min(1)
			->setMetaKey('field.label', 'Number')
			->setMetaKey('api.doc.description', 'The revision number of the resource: 1, 2, 3...');

		// Null is a revision too: "nothing is stored for this key", which is how a reset is kept in
		// the history rather than erasing it. Text and not a map: the bytes as written, so a format
		// telling `{}` from `[]` at any depth reads back what it wrote, which a PHP array cannot
		// hold. Medium, since a revised resource may be a whole page.
		$tb->string('content')->medium()->nullable()
			->setMetaKey('field.label', 'Content')
			->setMetaKey('api.doc.description', 'The content as written, or null when this revision removed it.');

		// `sha256:` and 64 hex digits.
		$tb->string('digest')->max(71)->nullable()
			->setMetaKey('field.label', 'Digest')
			->setMetaKey('api.doc.description', 'The SHA-256 of the content as written, or null with it.');

		$tb->map('meta')->default([])
			->setMetaKey('field.label', 'Meta')
			->setMetaKey('api.doc.description', 'What the owner of the namespace records about this revision.');

		$tb->string('note')->max(255)->truncate()->nullable()
			->setMetaKey('field.label', 'Note')
			->setMetaKey('api.doc.description', 'What the author said about the change.');

		// who wrote it, if anyone: none for a command or a seeder
		$tb->morph('author', TypeUtils::morphAnyId(), null, true);

		$tb->timestamps();

		// constraints
		$tb->collectIndex(static function (TableBuilder $tb): void {
			// Two writers based on one revision both ask for the next number: the database keeps one.
			$tb->unique('namespace', 'key', 'number');
		});
	});

	// A passkey: a credential a user's authenticator made for this site, signed in with in place of
	// a password. Its private half never leaves the authenticator; what is kept is what checks its
	// signatures.
	$ns->table('oz_passkeys', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_passkeys')
			->singular('oz_passkey')
			->columnPrefix('passkey')
			->meta('api.doc.description', 'A WebAuthn credential a user signs in with.');

		// columns
		$tb->id();

		$tb->morph('owner', TypeUtils::morphAnyId(), null, false);

		// base64url, as the browser names it: 1023 bytes at most, by WebAuthn.
		$tb->string('credential_id')->min(1)->max(1400)
			->setMetaKey('api.doc.description', 'The credential id, base64url.');

		// What the credential is found and kept unique by: an id is too long for an index.
		$tb->string('credential_hash')->min(64)->max(64)
			->setMetaKey('api.doc.description', 'The SHA-256 of the credential id, in hex.');

		$tb->string('name')->min(1)->max(60)->nullable()
			->setMetaKey('field.label', 'Name')
			->setMetaKey('api.doc.description', 'What the user calls it, when they named it.');

		// What it was made on, so an unnamed passkey can be told from the others.
		$tb->string('user_agent')->max(255)->truncate()->nullable()
			->setMetaKey('api.doc.description', 'The user agent of the browser it was made in.');

		$tb->map('public_key')->default([])
			->setMetaKey('api.doc.description', 'Its algorithm and its public key.');

		$tb->bigint('sign_count')->unsigned()->default(0)
			->setMetaKey('api.doc.description', 'The authenticator\'s signature counter, last seen.');

		$tb->timestamp('last_used_at')->nullable()
			->setMetaKey('api.doc.description', 'When it last signed its owner in.');

		$tb->bool('is_valid')->default(true);

		$tb->timestamps();

		// constraints
		$tb->collectIndex(static function (TableBuilder $tb): void {
			$tb->unique('credential_hash');
		});
	});

	// An identity a user holds at another site (Google, GitHub, an OpenID provider), linked to their
	// account so it signs them in. It never sets or replaces a password.
	$ns->table('oz_user_identities', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_user_identities')
			->singular('oz_user_identity')
			->columnPrefix('identity')
			->meta('api.doc.description', 'An external identity a user signs in with.');

		// columns
		$tb->id();

		$tb->morph('owner', TypeUtils::morphAnyId(), null, false);

		// The name the project gave the provider in `oz.auth.identity.providers`.
		$tb->string('provider')->min(1)->max(60)
			->setMetaKey('api.doc.description', 'The provider, as the project names it.');

		// Who the provider says the user is (`sub`): stable for them at that provider, never reused.
		$tb->string('subject')->min(1)->max(255)
			->setMetaKey('api.doc.description', 'The user\'s id at the provider.');

		// What the provider said when it was linked, so the user can tell two of one provider apart.
		$tb->string('email')->max(255)->truncate()->nullable()
			->setMetaKey(PersonalData::META, PersonalData::EMAIL->value)
			->setMetaKey('api.doc.description', 'The email address the provider gave, when it gave one.');

		$tb->timestamp('last_used_at')->nullable()
			->setMetaKey('api.doc.description', 'When it last signed its owner in.');

		$tb->timestamps();

		// constraints
		$tb->collectIndex(static function (TableBuilder $tb): void {
			$tb->unique('provider', 'subject');
		});
	});

	$ns->table('oz_domains', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_domains')
			->singular('oz_domain')
			->columnPrefix('domain')
			->meta('api.doc.description', 'A domain of its own attached to what a host pattern names, with its reach and its certificate.');

		// columns
		$tb->id();

		$tb->string('host')->min(4)->max(253)
			->setMetaKey('field.label', 'Domain')
			->setMetaKey('api.doc.description', 'The attached host name, lowercase.');

		$tb->string('scope')->min(1)->max(64)
			->setMetaKey('field.label', 'Scope')
			->setMetaKey('api.doc.description', 'The scope that serves it.');

		$tb->string('pattern')->min(1)->max(253)
			->setMetaKey('field.label', 'Host pattern')
			->setMetaKey('api.doc.description', 'The host pattern it answers as, such as {workspace}.example.com.');

		$tb->map('params')->default([])
			->setMetaKey('field.label', 'Pattern values')
			->setMetaKey('api.doc.description', 'The value of each part of the pattern, by name.');

		$tb->enum('attached_as', DomainActor::class)
			->setMetaKey('field.label', 'Attached as')
			->setMetaKey('api.doc.description', 'How its author relates to it: owner, admin or operator.');

		// Who attached it, when a user of the project did: an operator may be no user of it.
		$tb->morph('attached_by', TypeUtils::morphAnyId(), null, true);

		$tb->string('attached_by_name')->max(128)->truncate()->nullable()
			->setMetaKey('field.label', 'Attached by')
			->setMetaKey('api.doc.description', 'The name of who attached it, as given.');

		$tb->enum('reach', DomainReach::class)->default(DomainReach::CHECKING)
			->setMetaKey('field.label', 'Reach')
			->setMetaKey('api.doc.description', 'Whether the domain leads to the project, as the domain answers.');

		$tb->string('reach_why')->max(255)->truncate()->nullable()
			->setMetaKey('field.label', 'Why it does not reach')
			->setMetaKey('api.doc.description', 'What the domain answered when it did not reach the project.');

		$tb->timestamp('reach_checked_at')->nullable()
			->setMetaKey('field.label', 'Asked at')
			->setMetaKey('api.doc.description', 'When the domain was last asked.');

		$tb->timestamp('reach_next_at')
			->setMetaKey('field.label', 'Next ask at')
			->setMetaKey('api.doc.description', 'When the domain is asked next.');

		$tb->enum('cert_holder', CertificateHolder::class)->default(CertificateHolder::SERVER)
			->setMetaKey('field.label', 'Certificate held by')
			->setMetaKey('api.doc.description', 'Who holds its certificate: the server, a proxy in front, or given by hand.');

		$tb->string('cert_proxy')->max(64)->truncate()->nullable()
			->setMetaKey('field.label', 'Proxy')
			->setMetaKey('api.doc.description', 'The name of the proxy in front, when one holds the certificate.');

		$tb->enum('cert_state', CertificateState::class)->default(CertificateState::WAITING)
			->setMetaKey('field.label', 'Certificate state')
			->setMetaKey('api.doc.description', 'Where its certificate stands.');

		$tb->string('cert_why')->max(255)->truncate()->nullable()
			->setMetaKey('field.label', 'Why it failed')
			->setMetaKey('api.doc.description', 'Why its certificate was not issued.');

		$tb->timestamp('cert_valid_to')->nullable()
			->setMetaKey('field.label', 'Valid to')
			->setMetaKey('api.doc.description', 'When its certificate expires.');

		$tb->enum('cert_given_by', DomainActor::class)->nullable()
			->setMetaKey('field.label', 'Certificate given by')
			->setMetaKey('api.doc.description', 'Who gave the certificate by hand.');

		// The certificate given by hand, encrypted, and never answered back.
		$tb->string('cert_chain')->nullable();
		$tb->string('cert_key')->nullable();
		$tb->useColumn('cert_chain')->setPrivate();
		$tb->useColumn('cert_key')->setPrivate();

		$tb->int('cert_remind_days')->unsigned()->default(30)
			->setMetaKey('field.label', 'Remind before')
			->setMetaKey('api.doc.description', 'How many days before a certificate given by hand expires its reminder is sent.');

		$tb->enum('cert_remind_who', ReminderRecipients::class)->default(ReminderRecipients::ALL)
			->setMetaKey('field.label', 'Remind')
			->setMetaKey('api.doc.description', 'Who is reminded: all, the operators, or the owner.');

		$tb->timestamp('cert_reminded_at')->nullable()
			->setMetaKey('field.label', 'Reminded at')
			->setMetaKey('api.doc.description', 'When the reminder of the certificate in place was sent.');

		$tb->timestamps();

		// constraints
		$tb->collectIndex(static function (TableBuilder $tb): void {
			$tb->unique('host');
		});
	});

	$ns->table('oz_auths', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_auths')
			->singular('oz_auth')
			->columnPrefix('auth')
			->meta('api.doc.description', 'An authorization process record tracking verification state, codes, tokens, and retry limits.');

		// columns
		$tb->id();

		$tb->string('ref')->min(32)->max(128)
			->setMetaKey('field.label', 'Reference')
			->setMetaKey('api.doc.description', 'The unique reference token identifying this authorization process.');

		$tb->string('label')->min(1)->max(128)
			->setMetaKey('field.label', 'Label')
			->setMetaKey('api.doc.description', 'A human-readable label describing the purpose of this authorization.');

		$tb->string('refresh_key')->min(32)->max(128)
			->setMetaKey('field.label', 'Refresh Key')
			->setMetaKey('api.doc.description', 'A secret key used to refresh this authorization process.');

		$tb->string('provider')->min(1)->max(128)
			->setMetaKey('field.label', 'Provider')
			->setMetaKey('api.doc.description', 'The authorization provider name that owns this process (e.g. auth:provider:email:verify).');

		$tb->map('payload')->default([])
			->setMetaKey('field.label', 'Payload')
			->setMetaKey('api.doc.description', 'Arbitrary data provided by the authorization provider for this process.');

		$tb->string('code_hash')->max(128)
			->setMetaKey('field.label', 'Code Hash')
			->setMetaKey('api.doc.description', 'The hashed one-time code sent to the user for verification.');

		$tb->string('token_hash')->min(32)->max(128)
			->setMetaKey('field.label', 'Token Hash')
			->setMetaKey('api.doc.description', 'The hashed bearer token issued upon successful authorization.');

		$tb->enum('state', AuthorizationState::class)->default(AuthorizationState::PENDING)
			->setMetaKey('field.label', 'State')
			->setMetaKey('api.doc.description', 'The current state of this authorization process (pending, authorized, refused, etc.).');

		$tb->int('try_max')->unsigned()->default(1)
			->setMetaKey('field.label', 'Max Tries')
			->setMetaKey('api.doc.description', 'The maximum number of verification attempts allowed.');

		$tb->int('try_count')->unsigned()->default(0)
			->setMetaKey('field.label', 'Try Count')
			->setMetaKey('api.doc.description', 'The number of verification attempts made so far.');

		$tb->int('lifetime')->unsigned()
			->setMetaKey('field.label', 'Lifetime')
			->setMetaKey('api.doc.description', 'The validity duration of this authorization process in seconds.');

		$tb->timestamp('expire_at')
			->setMetaKey('field.label', 'Expires At')
			->setMetaKey('api.doc.description', 'The timestamp at which this authorization process expires.');
		$tb->useColumn('expire_at')->oldName('expire');

		$tb->map('permissions')->default([])
			->setMetaKey('field.label', 'Permissions')
			->setMetaKey('api.doc.description', 'Permissions granted by this authorization process once completed.');

		$tb->morph('owner', TypeUtils::morphAnyId(), null, true);

		$tb->bool('is_valid')->default(true)
			->setMetaKey('field.label', 'Is Valid')
			->setMetaKey('api.doc.description', 'Whether this authorization process is still active and usable.');

		$tb->timestamps();
		$tb->softDeletable();

		// constraints

		$tb->collectIndex(static function (TableBuilder $tb): void {
			$tb->unique('ref');
			$tb->unique('refresh_key');
			$tb->unique('token_hash');
		});
	});

	$ns->table('oz_migrations', static function (TableBuilder $tb): void {
		$tb->getTable()->setPrivate();

		$tb->plural('oz_migrations')
			->singular('oz_migration')
			->columnPrefix('migration')
			->meta('api.doc.description', 'Tracks the database migration history, the last entry represents the current database version.');

		// columns
		$tb->id();

		$tb->int('version')->unsigned()->min(1)
			->setMetaKey('field.label', 'Version')
			->setMetaKey('api.doc.description', 'The version number of the migration applied.');

		$tb->enum('mode', MigrationMode::class)->default(MigrationMode::FULL)
			->setMetaKey('field.label', 'Migration Mode')
			->setMetaKey('api.doc.description', 'The migration mode used for this migration.');

		$tb->timestamps();
	});
};
