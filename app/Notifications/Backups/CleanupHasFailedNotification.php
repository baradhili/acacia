<?php

namespace App\Notifications\Backups;

use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Events\CleanupHasFailed;

/**
 * The Acacia variant of spatie's cleanup-failure mail — same concise
 * shape as the backup-failure one (see BackupHasFailedNotification
 * for the basename pin). Unlike a backup failure, nothing else
 * records a cleanup exception's trace — CleanupJob logs the message
 * only and CleanupCommand swallows the exception — so the moment the
 * mail stops carrying the trace, this class report()s it to keep it
 * in the application log the mail points at.
 */
class CleanupHasFailedNotification extends ConciseFailureNotification
{
    public function __construct(public CleanupHasFailed $event) {}

    public function toMail(): MailMessage
    {
        report($this->event->exception);

        return $this->conciseFailureMail(
            subject: trans('backup::notifications.cleanup_failed_subject', ['application_name' => $this->applicationName()]),
            body: trans('backup::notifications.cleanup_failed_body', ['application_name' => $this->applicationName()]),
            exception: $this->event->exception,
        );
    }
}
