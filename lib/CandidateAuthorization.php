<?php
/**
 * Shared authorization helpers for candidate object-level access checks.
 */

include_once(LEGACY_ROOT . '/lib/Candidates.php');
include_once(LEGACY_ROOT . '/lib/Attachments.php');

class CandidateAuthorization
{
    public static function getCandidate($candidateID)
    {
        $candidates = new Candidates();
        return $candidates->get($candidateID);
    }

    public static function canAccessCandidate($candidateID, &$candidate = null)
    {
        $candidate = self::getCandidate($candidateID);
        return self::canAccessCandidateRecord($candidate);
    }

    public static function canAccessCandidateRecord($candidate)
    {
        if (empty($candidate))
        {
            return false;
        }

        if ($candidate['isAdminHidden'] == 1 &&
            $_SESSION['CATS']->getAccessLevel('candidates.hidden') < ACCESS_LEVEL_SA)
        {
            return false;
        }

        return true;
    }

    public static function getAttachment($attachmentID)
    {
        $attachments = new Attachments();
        return $attachments->get($attachmentID);
    }

    public static function canAccessBulkResume($attachment)
    {
        return isset($attachment['attachmentID'], $attachment['dataItemID']) &&
            $attachment['dataItemType'] == DATA_ITEM_BULKRESUME &&
            $attachment['dataItemID'] == 0 && $attachment['isResume'] == 1 &&
            $attachment['contentType'] !== 'catsbackup' &&
            $_SESSION['CATS']->getAccessLevel('candidates.show') >= ACCESS_LEVEL_READ &&
            $_SESSION['CATS']->getAccessLevel('candidates.search') >= ACCESS_LEVEL_READ;
    }

    public static function canAccessCandidateAttachment($attachmentID, &$attachment = null)
    {
        $attachment = self::getAttachment($attachmentID);
        return isset($attachment['attachmentID']) &&
            $attachment['dataItemType'] == DATA_ITEM_CANDIDATE &&
            ($attachment['contentType'] ?? null) !== 'catsbackup' &&
            $_SESSION['CATS']->getAccessLevel('candidates.show') >= ACCESS_LEVEL_READ &&
            self::canAccessCandidate($attachment['dataItemID']);
    }
}

?>
