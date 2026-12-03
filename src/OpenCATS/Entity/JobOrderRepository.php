<?php
namespace OpenCATS\Entity;
use OpenCATS\Entity\JobOrder;
use OpenCATS\Entity\JobOrderRepositoryException;

include_once(LEGACY_ROOT . '/lib/History.php');
include_once(LEGACY_ROOT . '/lib/Desks.php');
include_once(LEGACY_ROOT . '/lib/Sectors.php');

// FIXME: It's way too similar to CompanyRepository
// Remove duplicated code 
class JobOrderRepository
{
    private $databaseConnection;
    
    function __construct(\DatabaseConnection $databaseConnection)
    {
        $this->databaseConnection = $databaseConnection;
    }
    
    function persist(JobOrder $jobOrder, \History $history, $requireHistory = false)
    {
        $desks = new \Desks();
        $deskID = $jobOrder->getDeskID() === false
            ? $desks->getDefaultForUser($jobOrder->getEnteredBy())
            : $desks->validateAssignment($jobOrder->getDeskID());
        $sectorID = (new \Sectors())->validateAssignment($jobOrder->getSectorID());
        // FIXME: Is the OrNULL usage below correct? Can these fields be NULL?
        $sql = sprintf(
            "INSERT INTO joborder (
                is_speculative,
                first_actionable_at,
                sector_id,
                desk_id,
                title,
                client_job_id,
                company_id,
                contact_id,
                description,
                notes,
                duration,
                rate_max,
                type,
                is_hot,
                public,
                openings,
                openings_available,
                salary,
                city,
                state,
                country,
                company_department_id,
                start_date,
                entered_by,
                recruiter,
                owner,
                date_created,
                date_modified,
                questionnaire_id,
                status
            )
            VALUES (
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                %s,
                NOW(),
                NOW(),
                %s,
                %s
            )",
            $jobOrder->isSpeculative(),
            (!$jobOrder->isSpeculative() && \JobOrderStatuses::isActionable($jobOrder->getStatus())) ? 'NOW()' : 'NULL',
            $this->databaseConnection->makeQueryIntegerOrNULL($sectorID ?? -1),
            $this->databaseConnection->makeQueryIntegerOrNULL($deskID ?? -1),
            $this->databaseConnection->makeQueryString($jobOrder->getTitle()),
            $this->databaseConnection->makeQueryString($jobOrder->getCompanyJobId()),
            $this->databaseConnection->makeQueryInteger($jobOrder->getCompanyId()),
            $this->databaseConnection->makeQueryInteger($jobOrder->getContactId()),
            $this->databaseConnection->makeQueryString($jobOrder->getDescription()),
            $this->databaseConnection->makeQueryString($jobOrder->getNotes()),
            $this->databaseConnection->makeQueryString($jobOrder->getDuration()),
            $this->databaseConnection->makeQueryString($jobOrder->getMaxRate()),
            $this->databaseConnection->makeQueryString($jobOrder->getType()),
            ($jobOrder->isHot() ? '1' : '0'),
            ($jobOrder->isPublic() ? '1' : '0'),
            $this->databaseConnection->makeQueryInteger($jobOrder->getOpenings()),
            $this->databaseConnection->makeQueryInteger($jobOrder->getAvailableOpenings()),
            $this->databaseConnection->makeQueryString($jobOrder->getSalary()),
            $this->databaseConnection->makeQueryString($jobOrder->getCity()),
            $this->databaseConnection->makeQueryStringOrNULL($jobOrder->getState()),
            $this->databaseConnection->makeQueryStringOrNULL($jobOrder->getCountry()),
            $this->databaseConnection->makeQueryInteger($jobOrder->getDepartmentId()),
            $this->databaseConnection->makeQueryStringOrNULL($jobOrder->getStartDate()),
            $this->databaseConnection->makeQueryInteger($jobOrder->getEnteredBy()),
            $this->databaseConnection->makeQueryInteger($jobOrder->getRecruiter()),
            $this->databaseConnection->makeQueryInteger($jobOrder->getOwner()),
            // Questionnaire ID or NULL if none
            $jobOrder->getQuestionnaire() !== false ? $this->databaseConnection->makeQueryInteger($jobOrder->getQuestionnaire()) : 'NULL',
            $this->databaseConnection->makeQueryString($jobOrder->getStatus())
        );
        if ($result = $this->databaseConnection->query($sql)) {
            $jobOrderId = $this->databaseConnection->getLastInsertID();
            // FIXME: History should be split in HistoryService and History (Entity)
            // Also, the action of saving a history should not be explicitely done
            // by each Entity Service, but instead, each Entity Service should
            // dispatch a hook and the History Service should listen to all
            // hooks and persist the History entities.
            // That way, the code is more mantainable as not all Entities need to
            // be aware of History and vice-versa
            if (!$history->storeHistoryNew(DATA_ITEM_JOBORDER, $jobOrderId) && $requireHistory)
                throw new JobOrderRepositoryException('errorPersistingJobOrderHistory');
            return $jobOrderId;
        } else {
            throw new JobOrderRepositoryException('errorPersistingJobOrder');
        }
    }
}
