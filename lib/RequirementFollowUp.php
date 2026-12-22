<?php
include_once(LEGACY_ROOT . '/lib/RecruitmentRequirements.php');
include_once(LEGACY_ROOT . '/lib/SubmissionFollowUp.php');

/** Continuation for the exact committed qualification and its original record. */
class RequirementFollowUp
{
    public static function event($saved, $input)
    {
        $cursor = 0;
        try { $cursor = RecruitmentRequirements::id($input['beforeRequirement'] ?? null); }
        catch (InvalidArgumentException $error) { }
        return array('requirementID' => (int) $saved['requirement_id'], 'revision' => (int) $saved['revision'],
            'qualifiedAt' => $saved['qualified_at'], 'companyID' => (int) $saved['company_id'],
            'contactID' => $saved['contact_id'] ? (int) $saved['contact_id'] : null,
            'contactOrigin' => $saved['contact_id'] && is_string($input['contactID'] ?? null) &&
                $input['contactID'] == $saved['contact_id'], 'cursor' => $cursor);
    }

    public static function originURL($event, $reference = null)
    {
        $requirements = new RecruitmentRequirements();
        $index = CATSUtility::getIndexName();
        $fallback = $index . '?m=companies';
        if (!$requirements->can('companies.show')) return $index;
        $company = (new Companies())->get($event['companyID']);
        if (!$company) return $fallback;
        $url = $index . '?m=companies&a=show&companyID=' . $event['companyID'];
        $contact = null;
        if ($event['contactOrigin'] && $requirements->can('contacts.show'))
        {
            $contact = (new Contacts())->get($event['contactID']);
            if ($contact && $contact['companyID'] == $event['companyID'])
                $url = $index . '?m=contacts&a=show&contactID=' . $event['contactID'];
            else $contact = null;
        }
        try
        {
            $row = $requirements->get($event['requirementID']);
            if ($row['company_id'] != $event['companyID'] || ($contact && $row['contact_id'] != $event['contactID']))
                return $url . '#recruitment-requirements';
            return $url . ($event['cursor'] ? '&beforeRequirement=' . $event['cursor'] : '') .
                '&selectedRequirement=' . $event['requirementID'] . '&requirementView=details' .
                ($reference ? '&requirementOffer=' . rawurlencode($reference) : '') . '#requirement-' . $event['requirementID'];
        }
        catch (Throwable $error) { return $url . '#recruitment-requirements'; }
    }

    public static function formURL($reference)
    {
        return CATSUtility::getIndexName() . '?m=tasks&a=requirementFollowUp&reference=' . rawurlencode($reference);
    }
}
