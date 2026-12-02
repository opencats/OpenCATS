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

/**
 *	Data Item Saved Lists Library
 *	@package    CATS
 *	@subpackage Library
 */
class SavedLists
{
    public const ITEM_TABLES = array(
        DATA_ITEM_CANDIDATE => 'candidate',
        DATA_ITEM_COMPANY => 'company',
        DATA_ITEM_CONTACT => 'contact',
        DATA_ITEM_JOBORDER => 'joborder'
    );

    private $_db;


    public function __construct()
    {
        $this->_db = DatabaseConnection::getInstance();
    }


    /**
     * Returns all saved lists that the specified data item belongs to.
     *
     * @param flag data item type
     * @param flag data item type
     * @return array saved lists data
     */
    public function get($savedListID)
    {
        $sql = sprintf(
            "SELECT
                saved_list_id AS savedListID,
                description AS description,
                data_item_type AS dataItemType,
                is_dynamic AS isDynamic,
                datagrid_instance AS datagridInstance,
                parameters AS parameters,
                number_entries as numberEntries
            FROM
                saved_list
            WHERE
                saved_list_id = %s",
            $this->_db->makeQueryInteger($savedListID)
        );

        return $this->_db->getAssoc($sql);
    }

    /**
     * Returns relevant data for all saved lists, optionally restricted by data
     * item type.
     *
     * define('ALL_LISTS',     0);
     * define('STATIC_LISTS',  1);
     * define('DYNAMIC_LISTS', 2);
     *
     * @param flag data item type
     * @return array saved lists data
     */
     
    public function getAll($dataItemType = -1, $listType = ALL_LISTS)
    {
        if ($dataItemType != -1)
        {
            $typeCriterion = sprintf(
                'AND data_item_type = %s',
                $this->_db->makeQueryInteger($dataItemType)
            );
        }
        else
        {
            $typeCriterion = '';
        }
        
        if ($listType == STATIC_LISTS)
        {
            $typeCriterion .= ' AND is_dynamic = false';
        }

        if ($listType == DYNAMIC_LISTS)
        {
            $typeCriterion .= ' AND is_dynamic = true';
        }

        $sql = sprintf(
            "SELECT
                saved_list_id AS savedListID,
                data_item_type as dataItemType,
                description AS description,
                is_dynamic AS isDynamic,
                datagrid_instance as datagridInstance,
                parameters as parameters,
                created_by as createdBy,
                number_entries as numberEntries
            FROM
                saved_list
            WHERE
                1=1
            %s
            ORDER BY
                saved_list_id ASC",
            $typeCriterion
        );

        return $this->_db->getAllAssoc($sql);
    }

    /**
     * Returns the ID of a saved list based on its description.
     *
     * @param string saved list description
     * @return integer saved list ID or -1 on failure
     */
    public function getIDByDescription($description)
    {
        $sql = sprintf(
            "SELECT
                saved_list_id AS savedListID
            FROM
                saved_list
            WHERE
                description = %s",
            $this->_db->makeQueryString($description)
        );
        $rs = $this->_db->getAssoc($sql);

        if (empty($rs))
        {
            return -1;
        }

        return $rs['savedListID'];
    }

    /**
     * Updates a lists description.
     *
     * @param integer savedListID
     * @param string description
     * @return void
     */
    public function updateListName($savedListID, $description)
    {
        $sql = sprintf(
            "UPDATE
                saved_list
             SET
                description = %s,
                date_modified = NOW()
             WHERE
                saved_list_id = %s",
            $this->_db->makeQueryString($description),
            $savedListID
        );
        $rs = $this->_db->query($sql);
    }     
    
    /**
     * Adds a list.
     *
     * @param string list name
     * @return void
     */
    public function newListName($description, $dataItemType)
    {
        $sql = sprintf(
            "INSERT INTO
                saved_list
             SET
                description = %s,
                data_item_type = %s,
                is_dynamic = 0,
                number_entries = 0,
                created_by = %s,
                date_created = NOW(),
                date_modified = NOW()",
            $this->_db->makeQueryString($description),
            $dataItemType,
            $_SESSION['CATS']->getUserID()
        );
        $rs = $this->_db->query($sql);       
    }

    /**
     * Deletes a list.
     *
     * @param string list name
     * @return void
     */
    public function delete($savedListID)
    {
        $sql = sprintf(
            "DELETE FROM
                saved_list
             WHERE
                saved_list_id = %s",
            $savedListID
        );
        $rs = $this->_db->query($sql);

        $sql = sprintf(
            "DELETE FROM
                saved_list_entry
             WHERE
                saved_list_id = %s",
            $savedListID
        );
        $rs = $this->_db->query($sql);    
    }

    /**
     * Returns all saved lists that the specified data item belongs to.
     *
     * @param flag data item type
     * @param flag data item type
     * @return array saved lists data
     */
    public function getListsByItem($dataItemType, $dataItemID)
    {
        $sql = sprintf(
            "SELECT
                saved_list_entry.saved_list_entry_id AS savedListEntryID,
                saved_list_entry.saved_list_id AS savedListID,
                saved_list.description AS description
            FROM
                saved_list_entry
            LEFT JOIN saved_list
                ON saved_list.saved_list_id = saved_list_entry.saved_list_id
            WHERE
                saved_list_entry.data_item_id = %s
            AND
                saved_list_entry.data_item_type = %s",
            $this->_db->makeQueryInteger($dataItemID),
            $this->_db->makeQueryInteger($dataItemType)
        );

        return $this->_db->getAllAssoc($sql);
    }

    /**
     * Adds, renames, and deletes saved lists from list editor data.
     *
     * @param array list editor data
     * @param flag data item type
     * @return void
     */
    public function updateSavedLists($updates, $dataItemType)
    {
        foreach ($updates as $update)
        {
            switch ($update[2])
            {
                case LIST_EDITOR_ADD:
                    $sql = sprintf(
                        "INSERT INTO saved_list (
                            description,
                            data_item_type,
                            created_by,
                            date_created,
                            date_modified
                         )
                         VALUES (
                            %s,
                            %s,
                            %s,
                            NOW(),
                            NOW()
                        )",
                        $this->_db->makeQueryString($update[0]),
                        $this->_db->makeQueryInteger($dataItemType),
                        $_SESSION['CATS']->getUserID()
                    );
                    $this->_db->query($sql);

                    break;

                case LIST_EDITOR_REMOVE:
                    $sql = sprintf(
                        "DELETE FROM
                            saved_list_entry
                        WHERE
                            saved_list_id = %s",
                        $this->_db->makeQueryInteger($update[1])
                    );
                    $this->_db->query($sql);

                    $sql = sprintf(
                        "DELETE FROM
                            saved_list
                         WHERE
                            saved_list_id = %s",
                         $this->_db->makeQueryInteger($update[1])
                    );
                    $this->_db->query($sql);

                    break;

                case LIST_EDITOR_MODIFY:
                    $sql = sprintf(
                        "UPDATE
                            saved_list
                         SET
                            description = %s,
                            date_modified = NOW()
                         WHERE
                            saved_list_id = %s",
                         $this->_db->makeQueryString($update[0]),
                         $this->_db->makeQueryInteger($update[1])
                    );
                    $this->_db->query($sql);

                    $this->updateSavedListItemCountAndTimeStamp($update[1]);

                    break;

                default:
                    break;
            }
        }
    }
    
    /**
     * Adds records to static lists of the same type after validating the entire batch.
     */
    public function addEntryMany($savedListIDs, $dataItemType, $dataItemIDs)
    {
        if ((!is_int($dataItemType) && !is_string($dataItemType)) ||
            !ctype_digit((string) $dataItemType) || !isset(self::ITEM_TABLES[(int) $dataItemType]))
        {
            return false;
        }

        $dataItemType = (int) $dataItemType;
        $table = self::ITEM_TABLES[$dataItemType];
        $module = $dataItemType === DATA_ITEM_COMPANY ? 'companies' : $table . 's';
        $session = $_SESSION['CATS'];

        if ($session->getAccessLevel('lists') < ACCESS_LEVEL_EDIT ||
            $session->getAccessLevel($module . '.show') < ACCESS_LEVEL_READ)
        {
            return false;
        }

        $savedListIDs = (array) $savedListIDs;
        if (!$savedListIDs || !$dataItemIDs)
        {
            return false;
        }

        foreach (array_merge($savedListIDs, $dataItemIDs) as $id)
        {
            if ((!is_int($id) && !is_string($id)) || !ctype_digit((string) $id) ||
                (int) $id <= 0 || (int) $id > 2147483647)
            {
                return false;
            }
        }

        $savedListIDs = array_unique(array_map('intval', $savedListIDs));
        $dataItemIDs = array_unique(array_map('intval', $dataItemIDs));
        $listIDs = implode(',', $savedListIDs);
        $itemIDs = implode(',', $dataItemIDs);
        $itemIDColumn = $table . '_id';
        $hasHiddenRecords = $dataItemType === DATA_ITEM_CANDIDATE || $dataItemType === DATA_ITEM_JOBORDER;
        $hiddenColumn = $hasHiddenRecords ? ', is_admin_hidden AS isAdminHidden' : '';

        if (!$this->_db->beginTransaction())
        {
            return false;
        }

        try
        {
            $lists = $this->_db->getAllAssoc(
                "SELECT saved_list_id FROM saved_list
                 WHERE saved_list_id IN ($listIDs)
                 AND data_item_type = $dataItemType AND is_dynamic = 0
                 FOR UPDATE"
            );
            if (count($lists) !== count($savedListIDs))
            {
                return false;
            }

            $records = $this->_db->getAllAssoc(
                "SELECT $itemIDColumn$hiddenColumn FROM $table
                 WHERE $itemIDColumn IN ($itemIDs) FOR UPDATE"
            );
            if (count($records) !== count($dataItemIDs))
            {
                return false;
            }

            if ($dataItemType === DATA_ITEM_CANDIDATE)
            {
                include_once(LEGACY_ROOT . '/lib/CandidateAuthorization.php');
                foreach ($records as $record)
                {
                    if (!CandidateAuthorization::canAccessCandidateRecord($record))
                    {
                        return false;
                    }
                }
            }
            elseif ($dataItemType === DATA_ITEM_JOBORDER && $session->getAccessLevel('joborders.hidden') < ACCESS_LEVEL_SA)
            {
                foreach ($records as $record)
                {
                    if ($record['isAdminHidden'] == 1)
                    {
                        return false;
                    }
                }
            }

            if (!$this->_db->query(
                "INSERT INTO saved_list_entry (saved_list_id, data_item_type, data_item_id, date_created)
                 SELECT saved_list.saved_list_id, $dataItemType, item.$itemIDColumn, NOW()
                 FROM saved_list CROSS JOIN $table AS item
                 WHERE saved_list.saved_list_id IN ($listIDs)
                 AND item.$itemIDColumn IN ($itemIDs)
                 AND NOT EXISTS (
                     SELECT 1 FROM saved_list_entry
                     WHERE saved_list_entry.saved_list_id = saved_list.saved_list_id
                     AND saved_list_entry.data_item_type = $dataItemType
                     AND saved_list_entry.data_item_id = item.$itemIDColumn
                 )"
            ))
            {
                return false;
            }

            foreach ($savedListIDs as $savedListID)
            {
                if (!$this->updateSavedListItemCountAndTimeStamp($savedListID))
                {
                    return false;
                }
            }

            return $this->_db->commitTransaction();
        }
        finally
        {
            $this->_db->rollbackTransaction();
        }
    }

    public function removeEntryMany($savedListID, $dataItemType, $dataItemIDs)
    {
        $savedListID = $this->_db->makeQueryInteger($savedListID);
        $dataItemType = $this->_db->makeQueryInteger($dataItemType);
        $sql = sprintf(
            "DELETE saved_list_entry FROM saved_list_entry
             INNER JOIN saved_list ON saved_list.saved_list_id = saved_list_entry.saved_list_id
             WHERE saved_list.saved_list_id = %d
             AND saved_list.is_dynamic = 0
             AND saved_list.data_item_type = %d
             AND saved_list_entry.data_item_type = saved_list.data_item_type
             AND saved_list_entry.data_item_id IN (%s)",
            $savedListID,
            $dataItemType,
            implode(',', array_map('intval', $dataItemIDs))
        );

        if ($dataItemIDs && $this->_db->query($sql) && $this->_db->getAffectedRows() > 0)
        {
            $this->updateSavedListItemCountAndTimeStamp($savedListID);
        }
    }

    /*
     * Immediantly regenerates the number of entries count for a static list.
     * Execute this EVERY TIME any change is made to the static list (except for
     * initial static list creation and deleteion)
     */
    private function updateSavedListItemCountAndTimeStamp($savedListID)
    {
        $sql = sprintf(
            "UPDATE saved_list
             SET number_entries = (
                 SELECT COUNT(*) FROM saved_list_entry
                 WHERE saved_list_id = saved_list.saved_list_id
             ), date_modified = NOW()
             WHERE saved_list_id = %d",
            $this->_db->makeQueryInteger($savedListID)
        );

        return $this->_db->query($sql);
    }

    /**
     * Adds, renames, and deletes saved list entries from list editor data.
     *
     * @param array list editor data
     * @param integer data item ID
     * @param flag data item type
     * @return void
     */
    public function updateDataItemSavedLists($updates, $dataItemID, $dataItemType)
    {
        foreach ($updates as $update)
        {
            switch ($update[2])
            {
                case LIST_EDITOR_ADD:
                    // FIXME: There has to be some way to already know the ID...
                    $savedListID = $this->getIDByDescription($update[0]);

                    if ($savedListID == -1)
                    {
                        return;
                        break;
                    }

                    $sql = sprintf(
                        "INSERT INTO saved_list_entry (
                            saved_list_id,
                            data_item_type,
                            data_item_id,
                            date_created
                        )
                        VALUES (
                            %s,
                            %s,
                            %s,
                            NOW()
                        )",
                        $this->_db->makeQueryInteger($savedListID),
                        $this->_db->makeQueryInteger($dataItemType),
                        $this->_db->makeQueryInteger($dataItemID)
                    );
                    $this->_db->query($sql);
                    
                    $this->updateSavedListItemCountAndTimeStamp($savedListID);

                    break;

                case LIST_EDITOR_REMOVE:
                    $sql = sprintf(
                        "SELECT
                            saved_list_id AS savedListID
                        FROM
                            saved_list_entry
                         WHERE
                            saved_list_entry_id = %s",
                         $this->_db->makeQueryInteger($update[1])
                    );

                    $rs = $this->_db->getAssoc($sql);

                    $sql = sprintf(
                        "DELETE FROM
                            saved_list_entry
                         WHERE
                            saved_list_entry_id = %s",
                         $this->_db->makeQueryInteger($update[1])
                    );

                    $this->_db->query($sql);
                    
                    if (isset($rs['savedListID']))
                    {
                        $this->updateSavedListItemCountAndTimeStamp($rs['savedListID']);
                    }

                    break;

                /* This shouldn't happen. */
                case LIST_EDITOR_MODIFY:
                    $this->fatal(
                        'Tried to modify left side of double list. This '
                        . 'shouldn\'t have happened; please notify the CATS '
                        . 'Development Team at http://www.catsone.com/forum/ '
                        . 'of what you did to trigger this.'
                    );
                    break;

                default:
                    break;
            }
        }
    }
}

?>
