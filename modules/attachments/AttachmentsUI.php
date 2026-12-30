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

include_once(LEGACY_ROOT . '/lib/CommonErrors.php');
include_once(LEGACY_ROOT . '/lib/Attachments.php');
include_once(LEGACY_ROOT . '/lib/CandidateAuthorization.php');

class AttachmentsUI extends UserInterface
{
    /* This is how many bytes at a time we read and output from an attachment. */
    const ATTACHMENT_BLOCK_SIZE = 80192;


    public function __construct()
    {
        parent::__construct();

        $this->_authenticationRequired = true;
        $this->_moduleDirectory = 'attachments';
        $this->_moduleName = 'attachments';
        $this->_moduleTabText = '';
        $this->_subTabs = array();
    }


    public function handleRequest()
    {
        $action = $this->getAction();

        if (!eval(Hooks::get('ATTACHMENTS_HANDLE_REQUEST'))) return;

        switch ($action)
        {
            case 'getAttachment':
                $this->getAttachment();
                break;
                
            default:
                break;
        }
    }


    private function canDownload($attachment)
    {
        if ($attachment['contentType'] === 'catsbackup')
        {
            return $this->getUserAccessLevel('settings.createBackup') >= ACCESS_LEVEL_SA &&
                $attachment['dataItemType'] == DATA_ITEM_COMPANY &&
                $attachment['dataItemID'] == $_SESSION['CATS']->getSiteCompanyID();
        }

        $id = $attachment['dataItemID'];
        switch ($attachment['dataItemType'])
        {
            case DATA_ITEM_CANDIDATE:
                return $this->getUserAccessLevel('candidates.show') >= ACCESS_LEVEL_READ &&
                    CandidateAuthorization::canAccessCandidate($id);

            case DATA_ITEM_BULKRESUME:
                return CandidateAuthorization::canAccessBulkResume($attachment);

            case DATA_ITEM_JOBORDER:
                include_once(LEGACY_ROOT . '/lib/JobOrders.php');
                return JobOrders::canAccess($id);

            case DATA_ITEM_COMPANY:
                include_once(LEGACY_ROOT . '/lib/Companies.php');
                return $this->getUserAccessLevel('companies.show') >= ACCESS_LEVEL_READ &&
                    !empty((new Companies())->get($id));

            case DATA_ITEM_CONTACT:
                include_once(LEGACY_ROOT . '/lib/Contacts.php');
                return $this->getUserAccessLevel('contacts.show') >= ACCESS_LEVEL_READ &&
                    !empty((new Contacts())->get($id));

            default:
                return false;
        }
    }

    private function getAttachment()
    {
        // FIXME: Do we really need to mess with memory limits here? We're only reading ~80KB at a time...
        @ini_set('memory_limit', '128M'); 
        
        if (!$this->isRequiredIDValid('id', $_GET))
        {
            CommonErrors::fatal(
                COMMONERROR_BADINDEX, $this, 'No attachment ID specified.'
            );
        }

        $attachmentID = $_GET['id'];

        $attachments = new Attachments();
        $rs = $attachments->get($attachmentID);

        if (!isset($rs['attachmentID']) || !is_string($_GET['directoryNameHash'] ?? null) ||
            !hash_equals(md5($rs['directoryName']), $_GET['directoryNameHash']))
        {
            CommonErrors::fatal(
                COMMONERROR_BADFIELDS,
                $this,
                'Invalid id / directory / filename, or you do not have permission to access this attachment.'
            );
        }

        if (!$this->canDownload($rs))
        {
            CommonErrors::fatal(COMMONERROR_PERMISSION, $this, 'Invalid user level for action.');
        }

        $directoryName = $rs['directoryName'];
        $fileName      = $rs['storedFilename'];
        $filePath      = sprintf('attachments/%s/%s', $directoryName, $fileName);

        /* Check for the existence of the backup.  If it is gone, send the user to a page informing them to press back and generate the backup again. */
        if ($rs['contentType'] == 'catsbackup' && !file_exists($filePath))
        {
            CommonErrors::fatal(
                COMMONERROR_FILENOTFOUND,
                $this,
                'The specified backup file no longer exists. Please go back and regenerate the backup before downloading. We are sorry for the inconvenience.'
            );
        }
        
        // FIXME: Stream file rather than redirect? (depends on download preparer working).
        if (!eval(Hooks::get('ATTACHMENT_RETRIEVAL'))) return;

        /* Determine MIME content type of the file. */
        $contentType = Attachments::fileMimeType($fileName);

        /* Open the file and verify that it is readable. */
        $fp = @fopen($filePath, 'r');
        if ($fp === false)
        {
            CommonErrors::fatal(
                COMMONERROR_BADFIELDS,
                $this,
                'This attachment is momentarily offline, please try again later. The support staff has been notified.'
            );
        }

        /* Set headers for sending the file. */
        $inlineTypes = array('application/pdf', 'image/bmp', 'image/gif', 'image/jpeg', 'image/png', 'image/tiff');
        $inline = in_array($contentType, $inlineTypes, true);
        header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') .
            '; filename="' . addcslashes($fileName, '"\\') . '"');
        header('Content-Type: ' . ($inline ? $contentType : 'application/octet-stream'));
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . filesize($filePath));
        header('Pragma: no-cache');
        header('Expires: 0');
        
        /* Read the file in ATTACHMENT_BLOCK_SIZE-sized chunks from disk and
         * output to the browser.
         */
        while (!feof($fp))
        {
            print fread($fp, self::ATTACHMENT_BLOCK_SIZE);
        }
        
        fclose($fp);
        
        /* Exit to prevent output after the attachment. */
        exit();
    }

}

?>
