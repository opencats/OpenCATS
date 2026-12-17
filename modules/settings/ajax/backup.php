<?php
/*
 * OpenCATS
 *
 * Portions Copyright (C) 2005-2007 Cognizo Technologies, Inc.
 * Originally released as part of CATS Standard Edition under the
 * CATS Public License 1.1a.
 *
 * See LICENSE.md.
 */

include_once(dirname(__DIR__, 3) . '/ajax/bootstrap.php');

@ini_set('memory_limit', '512M');

include_once(LEGACY_ROOT . '/lib/Attachments.php');

$interface = new SecureAJAXInterface();

if ($_SERVER['REQUEST_METHOD'] !== 'POST')
{
    die('Invalid request.');
}

if ($_SESSION['CATS']->getAccessLevel(ACL::SECOBJ_ROOT) < ACCESS_LEVEL_SA)
{
    die('No permision.');
}

if (!isset($_POST['a']))
{
    die('No action.');
}

// Direct AJAX requests must use the same protected attachment directory as the dispatcher.
if (!chdir(LEGACY_ROOT))
{
    die('Backup directory is unavailable.');
}

$action = $_POST['a'];

$completedTasks = array();
function markCompleted($task)
{
    global $completedTasks;

    $completedTasks[] = $task;
}

function setStatusBackup($status, $progress)
{
    global $completedTasks;

    $directory = $_SESSION['CATS']->retrieveValueByName('backupDirectory');
    $statusData = json_encode(array(
        'status' => $status,
        'progress' => $progress,
        'completedTasks' => $completedTasks
    ), JSON_INVALID_UTF8_SUBSTITUTE);
    @file_put_contents($directory . 'progress.json', $statusData, LOCK_EX);
}

if ($action === 'progress')
{
    $directory = $_SESSION['CATS']->retrieveValueByName('backupDirectory');
    header('Content-Type: application/json');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo ($directory ? @file_get_contents($directory . 'progress.json') : false) ?: 'null';
    return;
}

if ($action === 'start' || $action === 'backup')
{
    // Serialize backup creation while the long-running request releases its session lock.
    $backupLock = @fopen('./attachments/.backup.lock', 'c');
    if ($backupLock === false || !flock($backupLock, LOCK_EX | LOCK_NB))
    {
        http_response_code(409);
        die('Backup storage is unavailable or another backup is running.');
    }
}

if ($action == 'start')
{
    $companyID = $_SESSION['CATS']->getSiteCompanyID();
    $attachmentsOnly = (isset($_POST['attachmentsOnly']) && !empty($_POST['attachmentsOnly']) &&
        $_POST['attachmentsOnly'] != 'false' && $_POST['attachmentsOnly'] != 'off');

    /* Delete any old backups. */
    $attachments = new Attachments();
    $attachments->deleteAll(
        DATA_ITEM_COMPANY,
        $companyID,
        "AND content_type = 'catsbackup'"
    );
    
    /* Build title string. */
    if ($attachmentsOnly)
    {
        $title = 'CATS Attachments Backup';
    }
    else
    {
        $title = 'CATS Backup';
    }

    $attachmentCreator = new AttachmentCreator();
    $attachmentCreator->createFromFile(
        DATA_ITEM_COMPANY, $companyID, 'catsbackup.bak', $title, 'catsbackup',
        false, false
    );
    if ($attachmentCreator->isError())
    {
        die($attachmentCreator->getError());
    }
    
    $attachmentID = $attachmentCreator->getAttachmentID();
    $directory = $attachmentCreator->getContainingDirectory();

    $_SESSION['CATS']->storeValueByName('backupDirectory', $directory);

    /* Build request parameters. */
    $extraPOSTData = '&attachmentID=' . $attachmentID;
    if ($attachmentsOnly)
    {
        $extraPOSTData .= '&attachmentsOnly=true';
    }

    echo '<script type="text/javascript">watchBackup(\'', $extraPOSTData,
        '\', \'settings:backup\');</script>';

}

if ($action == 'backup')
{
    include_once(LEGACY_ROOT . '/lib/FileCompressor.php');
    
	if( ini_get('safe_mode') )
	{
		//don't do anything in safe mode
	}
	else
	{
		/* Don't limit the execution time during backup. */
		set_time_limit(0);
	}
    
    // FIXME: Make this configurable.
    @ini_set('memory_limit', '192M');

    if (!isset($_POST['attachmentID']) || !ctype_digit((string) $_POST['attachmentID']))
    {
        die('Error: Invalid attachment ID.');
    }

    $backupAttachmentID = $_POST['attachmentID'];
    $attachmentsOnly = (isset($_POST['attachmentsOnly']) && !empty($_POST['attachmentsOnly']) &&
        $_POST['attachmentsOnly'] != 'false' && $_POST['attachmentsOnly'] != 'off');
    
    $db = DatabaseConnection::getInstance();

    /* Our "temp" path, as well as the path where the final zip file will be
     * saved.
     */
    $directory = $_SESSION['CATS']->retrieveValueByName('backupDirectory');
    $attachments = new Attachments();
    $backup = $attachments->get($backupAttachmentID);
    if (($backup['contentType'] ?? null) !== 'catsbackup' ||
        $backup['dataItemType'] != DATA_ITEM_COMPANY ||
        $backup['dataItemID'] != $_SESSION['CATS']->getSiteCompanyID() ||
        $directory !== './attachments/' . $backup['directoryName'])
    {
        die('Error: Invalid attachment ID.');
    }

    // Let authorised progress requests use this session during compression.
    session_write_close();

    /* Create a new zip file. */
    $zipFilePath = $directory . 'catsbackup.bak';
    $zipFileCreator = new ZipFileCreator($directory . 'catsbackup.bak', true);
    if (!$zipFileCreator->open())
    {
        setStatusBackup('Error: Failed to open zip file.', 0);
        die('Failed to open zip file.');
    }

    /* Backup the database if we're not in attachments-only mode. */
    if (!$attachmentsOnly)
    {
        include_once(LEGACY_ROOT . '/modules/install/backupDB.php');
        
        $SQLDumpPath = $directory . 'catsbackup.sql';
    
        /* Dump SQL tables to the filesystem. This will dump both a complete
         * schema and special CATS restore files split into ~1MB chunks.
         */
        $totalFiles = dumpDB($db, $SQLDumpPath, true);
        markCompleted('Dumping tables...');

        /* Add the complete database dump to the zip file. */
        setStatusBackup('Compressing database...', 0);
        $status = $zipFileCreator->addFileFromDisk(
            'database',
            $SQLDumpPath
        );
        @unlink($SQLDumpPath);

        /* Fail out if we were't successful writing the file to the zip. */
        if (!$status)
        {
            setStatusBackup('Error: Failed to add database to zip file.', 0);
            $zipFileCreator->abort();
            die('Failed to add database to zip file.');
        }
        markCompleted('Compressing SQL dump...');

        /* Add the CATS restore files to the zip file. */
        for ($i = 0; $i < $totalFiles; ++$i)
        {
            $fileNumber = $i + 1;
        
            setStatusBackup(
                sprintf(
                    'Compressing database (%s of %s files processed)...',
                    $fileNumber,
                    $totalFiles
                ),
                ($fileNumber / $totalFiles)
            );

            $status = $zipFileCreator->addFileFromDisk(
                'db/catsbackup.sql.' . $i,
                $SQLDumpPath . '.' . $i
            );
            if (!$status)
            {
                setStatusBackup(
                    'Error: Failed to add database part to zip file.', 0
                );
                $zipFileCreator->abort();
                die('Failed to add database part to zip file.');
            }
        
            @unlink($SQLDumpPath . '.' . $i);
        }
        markCompleted('Compressing database for CATS restore...');
    }

    /* Add all attachments except the archive being written. */
    // FIXME: SQL shouldn't be trickling up to this layer.

    /* Get attachments metadata. */
    $sql = sprintf(
        "SELECT
            directory_name,
            stored_filename,
            attachment_id
        FROM
            attachment
        WHERE
            attachment_id <> %s",
        $db->makeQueryInteger($backupAttachmentID)
    );
    $db->query($sql);
    $totalAttachments = $db->getNumRows();

    /* Add each attachment to the zip file. */
    $attachmentCount = 0;
    while (true)
    {
        $row = $db->getAssoc();
        if (empty($row))
        {
            break;
        }

        ++$attachmentCount;
        $relativePath = sprintf(
            'attachments/%s/%s',
            $row['directory_name'],
            $row['stored_filename']
        );
        if (!file_exists($relativePath)) {
            setStatusBackup(
                sprintf(
                    '%s - Skipping attachment as it\'s missing on the file system (%s of %s files processed)...',
                    $relativePath,
                    $attachmentCount,
                    $totalAttachments
                ),
                ($attachmentCount / $totalAttachments)
            );
            continue;
        }

        setStatusBackup(
            sprintf(
                '%s - Adding attachments (%s of %s files processed)...',
                $relativePath,
                $attachmentCount,
                $totalAttachments
            ),
            ($attachmentCount / $totalAttachments)
        );
        $attachmentID = $row['attachment_id'];
        
        if (!eval(Hooks::get('FORCE_ATTACHMENT_LOCAL'))) return;
        
        $status = $zipFileCreator->addFileFromDisk(
            $relativePath, $relativePath
        );
    }
    markCompleted('Adding attachments...');

    /* Finalize the zip file and write it to disk. */
    setStatusBackup('Writing backup...', 1);
    $status = $zipFileCreator->finalize();
    if (!$status)
    {
        setStatusBackup('Error: Failed to write zip file.', 0);
        die('Failed to add write zip file.');
    }

    /* Update attachment metadata for the zip file now that it's completed. */
    $md5sum   = @md5_file($zipFilePath);
    $fileSize = (int) @filesize($zipFilePath) / 1024;

    $attachments->setSizeMD5($backupAttachmentID, $fileSize, $md5sum);

    echo '<html><head>',
         '<script type="text/javascript">parent.backupFinished();</script>',
         '</head><body>Backup Finished.</body></html>';
}

?>
