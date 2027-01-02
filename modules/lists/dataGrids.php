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
 
include_once(LEGACY_ROOT . '/lib/Companies.php');
include_once(LEGACY_ROOT . '/lib/Hooks.php');
include_once(LEGACY_ROOT . '/lib/Width.php');

class ListsDataGrid extends DataGrid
{   
    // FIXME: Fix ugly indenting - ~400 character lines = bad.
    public function __construct($parameters, $misc)
    {
        /* Pager configuration. */
        $this->_tableWidth = new Width(100, '%');
        $this->_defaultAlphabeticalSortBy = 'description';
        $this->ajaxMode = false;
        $this->showExportCheckboxes = true; //BOXES WILL NOT APPEAR UNLESS SQL ROW exportID IS RETURNED!
        $this->showActionArea = true;
        $this->showChooseColumnsBox = true;
        $this->allowResizing = true;

        $this->defaultSortBy = 'description';
        $this->defaultSortDirection = 'DESC';
   
        $this->_defaultColumns = array( 
            array('name' => 'Attachments', 'width' => 10),
            array('name' => 'Name', 'width' => 255),
            array('name' => 'Jobs', 'width' => 40),
            array('name' => 'City', 'width' => 90),
            array('name' => 'State', 'width' => 50),
            array('name' => 'Phone', 'width' => 85),
            array('name' => 'Owner', 'width' => 65),
            array('name' => 'Created', 'width' => 60),
            array('name' => 'Modified', 'width' => 60),
        );
   
        $this->_classColumns = array(
            'Count' =>         array ('select'          => 'number_entries as numberEntries',
                                      'pagerRender'     => 'return $rsData[\'numberEntries\'];',
                                      'pagerWidth'      => 45,
                                      'alphaNavigation' => false,
                                      'pagerOptional'   => true,
                                      'sortableColumn'  => 'number_entries',
                                      'filter'          => 'number_entries',
                                      'filterTypes'     => '===>=<'),
            'Description' =>   array('select'         => '', 
                                      'pagerRender'    => 'return \'<a href="'.CATSUtility::getIndexName().'?m=lists&amp;a=showList&amp;savedListID=\'.$rsData[\'savedListID\'].\'">\'.htmlspecialchars($rsData[\'description\']).\'</a>\';',
                                      'sortableColumn' => 'description',
                                      'pagerWidth'     => 355,
                                      'pagerOptional'  => false,
                                      'filter'         => 'saved_list.description'),
            'List Type' =>      array('pagerRender'    => 'return ($rsData[\'isDynamic\']==1?\'Dynamic\':\'Static\');',
                                      'sortableColumn' => 'isDynamic',
                                      'pagerWidth'     => 75,
                                      'pagerOptional'  => true,
                                      'filter'         => 'IF(saved_list.is_dynamic = 1, \'Dynamic\', \'Static\')'),
            'Data Type' =>      array('select'         => 'data_item_type.short_description AS dataItemTypeSortDesc', 
                                      'join'           => 'LEFT JOIN data_item_type on data_item_type.data_item_type_id = saved_list.data_item_type',
                                      'pagerRender'    => 'return ($rsData[\'dataItemTypeSortDesc\']);',
                                      'sortableColumn' => 'dataItemTypeSortDesc',
                                      'pagerWidth'     => 75,
                                      'pagerOptional'  => true,
                                      'filter'         => 'data_item_type.short_description'),
            'Owner' =>          array('select'   => 'owner_user.first_name AS ownerFirstName,' .
                                                    'owner_user.last_name AS ownerLastName,' .
                                                    'CONCAT(owner_user.last_name, owner_user.first_name) AS ownerSort',
                                      'join'     => 'LEFT JOIN user AS owner_user ON saved_list.created_by = owner_user.user_id',
                                      'pagerRender'      => 'return Template::escapeHtml(StringUtility::makeInitialName($rsData[\'ownerFirstName\'], $rsData[\'ownerLastName\'], false, LAST_NAME_MAXLEN));',
                                      'exportRender'     => 'return $rsData[\'ownerFirstName\'] . " " .$rsData[\'ownerLastName\'];',
                                      'sortableColumn'     => 'ownerSort',
                                      'pagerWidth'    => 75,
                                      'alphaNavigation' => true,
                                      'filter'         => 'CONCAT(owner_user.first_name, owner_user.last_name)'),
            'Created' =>        array('select'   => 'DATE_FORMAT(saved_list.date_created, \'%m-%d-%y\') AS dateCreated',
                                      'pagerRender'      => 'return $rsData[\'dateCreated\'];',
                                      'sortableColumn'     => 'dateCreatedSort',
                                      'pagerWidth'    => 60,
                                      'filterHaving' => 'DATE_FORMAT(saved_list.date_created, \'%m-%d-%y\')'),
            'Modified' =>       array('select'   => 'DATE_FORMAT(saved_list.date_modified, \'%m-%d-%y\') AS dateModified',
                                      'pagerRender'      => 'return $rsData[\'dateModified\'];',
                                      'sortableColumn'     => 'dateModifiedSort',
                                      'pagerWidth'    => 60,
                                      'pagerOptional' => true,
                                      'filterHaving' => 'DATE_FORMAT(saved_list.date_modified, \'%m-%d-%y\')')
        );

        $this->_defaultColumns = array(
            array('name' => 'Count', 'width' => 45),
            array('name' => 'Description', 'width' => 355),
            array('name' => 'Data Type', 'width' => 75),
            array('name' => 'List Type', 'width' => 75),
            array('name' => 'Owner', 'width' => 75),
            array('name' => 'Created', 'width' => 60),
            array('name' => 'Modified', 'width' => 60),
        );
   
        parent::__construct("lists:ListsDataGrid", $parameters, $misc);
    }
    
    /**
     * Returns the sql statment for the pager.
     *
     * @return array clients data
     */
    public function getSQL($selectSQL, $joinSQL, $whereSQL, $havingSQL, $orderSQL, $limitSQL, $distinct = '')
    {   
        $sql = sprintf(
            "SELECT SQL_CALC_FOUND_ROWS %s
                saved_list_id as savedListID,
                description as description,
                data_item_type as dataItemType,
                is_dynamic as isDynamic,
                datagrid_instance as datagridInstance,
                parameters as parameters,
                created_by as createdBy,
                saved_list.date_created as dateCreatedSort,
                saved_list.date_modified as dateModifiedSort,
            %s
            FROM
                saved_list
            LEFT JOIN user
                ON user.user_id = saved_list.created_by
            %s
            WHERE
                1=1
            %s
            GROUP BY saved_list.saved_list_id
            %s
            %s
            %s",
            $distinct,
            $selectSQL,
            $joinSQL,
            (strlen($whereSQL) > 0) ? ' AND ' . $whereSQL : '',
            (strlen($havingSQL) > 0) ? ' HAVING ' . $havingSQL : '',
            $orderSQL,
            $limitSQL
        );

        return $sql;
    }

    /**
     * Adds more options to the action area on the pager.  Overloads 
     * DataGrid Inner Action Area function.
     *
     * @return html innerActionArea commands.
     */    
    public function getInnerActionArea()
    {
        $html = parent::getInnerActionArea();
        if ($_SESSION['CATS']->getAccessLevel('export') < ACCESS_LEVEL_SA)
        {
            return $html;
        }

        
        $newParameterArray = $this->_parameters;
        
        $newParameterArray['exportIDs'] = '<dynamic>';

        $html .= sprintf(
            '<a href="javascript:void(0);" onclick="window.location.href=\'%s?m=export&amp;a=exportByDataGrid&amp;i=%s&amp;p=%s&amp;&dynamicArgument%s=\' + serializeArray(exportArray%s);">Export Selected</a><br />',
            CATSUtility::getIndexName(),
            urlencode($this->_instanceName),
            urlencode(json_encode($newParameterArray)),
            urlencode($this->_instanceName),
            md5($this->_instanceName)
        );
         
        //$html .= sprintf(
        //            '<a href="">Delete Selected</a><br />'
        //         );       
        
        return $html;
    }
}

?>
