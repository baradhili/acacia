<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Events\BackupHasFailed;

/**
 * The Acacia variant of spatie's backup-failure mail — concise per
 * ConciseFailureNotification, with no stack dump in the body. Nothing
 * is lost by dropping the trace from the mail: spatie's BackupCommand
 * report()s the exception before firing the event, so the full trace
 * is already in the application log the mail points at. The class
 * name must keep the parent's basename — spatie's EventHandler
 * resolves a notification for each event by basename over the config
 * map, which is how this subclass swaps in for the vendor original.
 */
class BackupHasFailedNotification extends ConciseFailureNotification
{
    public function __construct(public BackupHasFailed $event) {}

    public function toMail(): MailMessage
    {
        return $this->conciseFailureMail(
            subject: trans('backup::notifications.backup_failed_subject', ['application_name' => $this->applicationName()]),
            body: trans('backup::notifications.backup_failed_body', ['application_name' => $this->applicationName()]),
            exception: $this->event->exception,
        );
    }
}
