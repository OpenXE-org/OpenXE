<?php

declare(strict_types=1);

/*
 * Fetch unread mails from accounts enabled for incoming e-invoice import.
 * XML and PDF attachments are imported; processed mails are never deleted here.
 */

use Xentral\Components\Logger\Logger;
use Xentral\Components\MailClient\MailClientFactory;
use Xentral\Modules\SystemMailClient\MailClientConfigProvider;
use Xentral\Modules\SystemMailer\Service\EmailAccountGateway;
use Xentral\Modules\Verbindlichkeit\Service\IncomingEInvoiceImportService;

$DEBUG = 0;

/** @var ApplicationCore $app */
/** @var Logger $logger */
$logger = $app->Container->get('Logger');
$cronjobname = 'erechnung_eingang';

// Recover stale mutex after 15 minutes (e.g. if a previous worker terminated abnormally)
$app->DB->Update(
    "UPDATE `prozessstarter` SET `mutex` = 0, `mutexcounter` = 0"
    . " WHERE `parameter` = '" . $cronjobname . "' AND `mutex` = 1"
    . " AND `letzteausfuerhung` < DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
);

$mutex = $app->DB->Select(
    "SELECT MAX(`mutex`) FROM `prozessstarter` WHERE (`parameter` = '" . $cronjobname . "')"
);
if ($mutex) {
    $app->DB->Update(
        "UPDATE `prozessstarter` SET `mutexcounter` = `mutexcounter` + 1"
        . " WHERE `mutex` = 1 AND (`parameter` = '" . $cronjobname . "')"
    );
    return;
}
$app->DB->Update(
    "UPDATE `prozessstarter` SET `mutex` = 1, `mutexcounter` = 0, `letzteausfuerhung` = NOW()"
    . " WHERE (`parameter` = '" . $cronjobname . "')"
);

try {
    // This cronjob must remain runnable before the optional schema update is installed.
    $erechnungImportColumn = $app->DB->SelectArr(
        "SHOW COLUMNS FROM `emailbackup` LIKE 'erechnung_import'"
    );
    if (empty($erechnungImportColumn)) {
        $logger->error(
            'E-invoice import skipped: emailbackup.erechnung_import does not exist yet.'
        );
        return;
    }
    $erechnungOrdnerColumn = $app->DB->SelectArr(
        "SHOW COLUMNS FROM `emailbackup` LIKE 'erechnung_ordner'"
    );
    $erechnungProjektColumn = $app->DB->SelectArr(
        "SHOW COLUMNS FROM `emailbackup` LIKE 'erechnung_projekt'"
    );
    $erechnungSaveEmlColumn = $app->DB->SelectArr(
        "SHOW COLUMNS FROM `emailbackup` LIKE 'erechnung_save_eml'"
    );
    $folderSelect = !empty($erechnungOrdnerColumn)
        ? '`erechnung_ordner`'
        : "'' AS `erechnung_ordner`";
    $projektSelect = !empty($erechnungProjektColumn)
        ? '`erechnung_projekt`'
        : "0 AS `erechnung_projekt`";
    $saveEmlSelect = !empty($erechnungSaveEmlColumn)
        ? '`erechnung_save_eml`'
        : "0 AS `erechnung_save_eml`";

    $accountRows = $app->DB->SelectArr(
        'SELECT `id`, ' . $folderSelect . ', ' . $projektSelect . ', ' . $saveEmlSelect . ' FROM `emailbackup`'
        . ' WHERE `erechnung_import` = 1 AND `geloescht` = 0 ORDER BY `id` ASC'
    );
    if (empty($accountRows)) {
        return;
    }

    /** @var EmailAccountGateway $accountGateway */
    $accountGateway = $app->Container->get('EmailAccountGateway');
    /** @var MailClientFactory $factory */
    $factory = $app->Container->get('MailClientFactory');
    /** @var MailClientConfigProvider $configProvider */
    $configProvider = $app->Container->get('MailClientConfigProvider');
    $importService = new IncomingEInvoiceImportService($app);
    $processedCount = 0;

    foreach ($accountRows as $accountRow) {
        $account = null;
        $mailClient = null;
        $connected = false;
        $targetFolder = trim((string)($accountRow['erechnung_ordner'] ?? ''));
        $erechnungProjekt = (int)($accountRow['erechnung_projekt'] ?? 0);
        $saveEml = !empty($accountRow['erechnung_save_eml']);

        try {
            $account = $accountGateway->getEmailAccountById((int)$accountRow['id']);
            $logger->debug(
                'Start IMAP e-invoice import for {email}',
                ['email' => $account->getEmailAddress(), 'account_id' => $account->getId()]
            );

            $mailConfig = $configProvider->createImapConfigFromAccount($account);
            $mailClient = $factory->createImapClient($mailConfig);
            $mailClient->connect();
            $connected = true;
            $mailClient->selectFolder('INBOX');

            $criteria = 'UNSEEN';
            if ($account->getImportStartDateAsString() !== '0000-00-00') {
                $criteria .= ' SINCE ' . date(
                    'd-M-Y',
                    strtotime($account->getImportStartDateAsString())
                );
            }
            $searchResult = $mailClient->searchMessages($criteria);
            // Process descending so sequence numbers of lower messages remain stable if copied+expunged
            rsort($searchResult, SORT_NUMERIC);
            $logger->debug(
                'Unread e-invoice emails to inspect: {message_count}',
                ['message_count' => count($searchResult), 'account_id' => $account->getId()]
            );

            $needsExpunge = false;
            $restoreUnreadFlags = static function ($client, int $msgNo, array $originalFlags, bool $usedPeek): void {
                if ($usedPeek) {
                    return;
                }
                $withoutSeen = array_values(array_filter(
                    $originalFlags,
                    static fn($flag): bool => strcasecmp((string)$flag, '\\Seen') !== 0 && strcasecmp((string)$flag, 'Seen') !== 0
                ));
                $client->setFlags($msgNo, $withoutSeen);
            };

            foreach ($searchResult as $messageNumber) {
                $msgNo = (int)$messageNumber;
                $usedPeek = false;
                $originalFlags = [];
                try {
                    // Prefer BODY.PEEK[] so fetching never marks unrelated or failed mails as \Seen
                    if (method_exists($mailClient, 'fetchMessagePeek')) {
                        $message = $mailClient->fetchMessagePeek($msgNo);
                        $usedPeek = true;
                    } else {
                        $message = $mailClient->fetchMessage($msgNo);
                    }
                    $originalFlags = array_values($message->getFlags());

                    $relevantAttachments = [];
                    foreach ($message->getAttachments() as $attachment) {
                        $filename = $attachment->getFileName();
                        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
                        $contentType = strtolower(trim($attachment->getContentType()));
                        if (
                            $extension === 'xml'
                            || $extension === 'pdf'
                            || $contentType === 'application/xml'
                            || $contentType === 'text/xml'
                            || $contentType === 'application/pdf'
                        ) {
                            $relevantAttachments[] = $attachment;
                        }
                    }

                    // Do not touch unrelated emails (e.g. support tickets without PDF/XML attachments)
                    if (empty($relevantAttachments)) {
                        $restoreUnreadFlags($mailClient, $msgNo, $originalFlags, $usedPeek);
                        continue;
                    }

                    $messageIdHeader = $message->getHeader('message-id');
                    $context = [
                        'projekt' => $erechnungProjekt > 0 ? $erechnungProjekt : $account->getProjectId(),
                        'ersteller' => 'E-Rechnung-Import',
                        'sender_email' => $message->getSender()->getEmail(),
                        'subject' => (string)$message->getSubject(),
                        'message_id' => $messageIdHeader !== null ? $messageIdHeader->getValue() : '',
                        'eml_content' => $saveEml ? (string)$message->getRawContent() : '',
                        'save_eml' => $saveEml,
                        'fallback_docscan' => true,
                    ];

                    $messageSucceeded = true;
                    foreach ($relevantAttachments as $attachment) {
                        $filename = $attachment->getFileName();
                        try {
                            $result = $importService->importAttachment(
                                $attachment->getContent(),
                                $filename,
                                $context
                            );
                            $status = (string)($result['status'] ?? '');
                            if ($status === 'unreadable_xml') {
                                if (empty($result['file_id'])) {
                                    $messageSucceeded = false;
                                }
                                $logger->warning(
                                    'Unreadable XML e-invoice attachment requires manual review',
                                    [
                                        'status' => $status,
                                        'account_id' => $account->getId(),
                                        'message_number' => $msgNo,
                                        'filename' => $filename,
                                        'file_id' => $result['file_id'] ?? 0,
                                        'sha256' => $result['sha256'] ?? '',
                                        'error' => $result['error'] ?? '',
                                    ]
                                );
                            } else {
                                $logger->debug(
                                    'E-invoice attachment processed: {status}',
                                    [
                                        'status' => $status,
                                        'account_id' => $account->getId(),
                                        'message_number' => $msgNo,
                                        'filename' => $filename,
                                        'sha256' => $result['sha256'] ?? '',
                                    ]
                                );
                            }
                        } catch (Throwable $attachmentError) {
                            $messageSucceeded = false;
                            $logger->error(
                                'Failed to import e-invoice attachment',
                                [
                                    'error' => (string)$attachmentError,
                                    'account_id' => $account->getId(),
                                    'message_number' => $msgNo,
                                    'filename' => $filename,
                                ]
                            );
                        }
                    }

                    if (!$messageSucceeded) {
                        // Keep the mail unread so a transient or archival error can be retried.
                        $restoreUnreadFlags($mailClient, $msgNo, $originalFlags, $usedPeek);
                        continue;
                    }

                    $finalFlags = array_values(array_unique(array_merge($originalFlags, ['\\Seen'])));
                    $mailClient->setFlags($msgNo, $finalFlags);
                    $processedCount++;

                    if ($targetFolder !== '') {
                        try {
                            // Safe IMAP move: copy first, only mark deleted in INBOX if copy succeeded
                            $mailClient->copyMessage($msgNo, $targetFolder);
                            $mailClient->deleteMessage($msgNo);
                            $needsExpunge = true;
                        } catch (Throwable $moveError) {
                            // Mail remains safely in INBOX (marked as seen) if copy fails
                            $logger->error(
                                'Failed to move processed e-invoice email to target folder',
                                [
                                    'error' => (string)$moveError,
                                    'account_id' => $account->getId(),
                                    'message_number' => $msgNo,
                                    'target_folder' => $targetFolder,
                                ]
                            );
                        }
                    }
                } catch (Throwable $messageError) {
                    try {
                        $restoreUnreadFlags($mailClient, $msgNo, $originalFlags, $usedPeek);
                    } catch (Throwable $flagRestoreError) {
                        // Ignore secondary flag-restore failure
                    }
                    $logger->error(
                        'Failed to process e-invoice email',
                        [
                            'error' => (string)$messageError,
                            'account_id' => $account->getId(),
                            'message_number' => $msgNo,
                        ]
                    );
                }
            }
            if ($needsExpunge) {
                $mailClient->expunge();
            }
        } catch (Throwable $accountError) {
            $logger->error(
                'E-invoice import failed for email account',
                [
                    'error' => (string)$accountError,
                    'account_id' => (int)$accountRow['id'],
                ]
            );
        } finally {
            if ($connected && $mailClient !== null) {
                try {
                    $mailClient->disconnect();
                } catch (Throwable $disconnectError) {
                    $logger->error(
                        'Failed to disconnect e-invoice IMAP client',
                        ['error' => (string)$disconnectError, 'account_id' => (int)$accountRow['id']]
                    );
                }
            }
        }
    }

    $logger->debug(
        'E-invoice import processed {message_count} emails',
        ['message_count' => $processedCount]
    );
} catch (Throwable $e) {
    $logger->error('E-invoice import aborted', ['error' => (string)$e]);
} finally {
    $app->DB->Update(
        "UPDATE `prozessstarter` SET `mutex` = 0, `mutexcounter` = 0"
        . " WHERE (`parameter` = '" . $cronjobname . "')"
    );
}
