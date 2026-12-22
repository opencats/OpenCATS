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

include_once(__DIR__ . '/bootstrap.php');

include_once(LEGACY_ROOT . '/lib/Pipelines.php');
include_once(LEGACY_ROOT . '/lib/Template.php');
include_once(LEGACY_ROOT . '/lib/TemplateUtility.php');
include_once(LEGACY_ROOT . '/lib/StringUtility.php');
include_once(LEGACY_ROOT . '/lib/CATSUtility.php');
include_once(LEGACY_ROOT . '/lib/Hooks.php');
include_once(LEGACY_ROOT . '/lib/JobOrders.php');

$interface = new SecureAJAXInterface();

$sortFields = array(
    '', 'undefined', 'ratingValue', 'firstName', 'lastName', 'state',
    'dateCreatedInt', 'addedByAbbrName', 'status', 'lastActivity'
);
if (!is_string($_REQUEST['joborderID'] ?? null) ||
    !is_string($_REQUEST['page'] ?? null) ||
    !is_string($_REQUEST['entriesPerPage'] ?? null) ||
    !$interface->isRequiredIDValid('joborderID', false) ||
    !$interface->isRequiredIDValid('page') ||
    !$interface->isRequiredIDValid('entriesPerPage', false) ||
    !in_array($_REQUEST['sortBy'] ?? null, $sortFields, true) ||
    !in_array($_REQUEST['sortDirection'] ?? null, array('', 'undefined', 'asc', 'desc'), true))
{
    $interface->outputXMLErrorPage(-1, 'Invalid input.');
    die();
}

$jobOrderID = (int) $_REQUEST['joborderID'];
$page = (int) $_REQUEST['page'];
$entriesPerPage = max(1, min((int) $_REQUEST['entriesPerPage'], 99999));
$sortBy = $_REQUEST['sortBy'];
$sortDirection = $_REQUEST['sortDirection'];
$indexFile = $_REQUEST['indexFile'] ?? '';
if (!is_string($indexFile) || !preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z/', $indexFile))
{
    $indexFile = 'index.php';
}
$isPopup = ($_REQUEST['isPopup'] ?? '') === '1';
$sessionCookie = $_SESSION['CATS']->getCookie();

if ($_SESSION['CATS']->getAccessLevel('joborders.show') < ACCESS_LEVEL_READ ||
    $_SESSION['CATS']->getAccessLevel('candidates.show') < ACCESS_LEVEL_READ)
{
    $interface->outputXMLErrorPage(-1, 'Job order is unavailable.');
    die();
}

$jobOrders = new JobOrders();
$jobOrdersData = $jobOrders->get($jobOrderID);
if (empty($jobOrdersData) ||
    ($jobOrdersData['isAdminHidden'] == 1 &&
     $_SESSION['CATS']->getAccessLevel('joborders.hidden') < ACCESS_LEVEL_SA))
{
    $interface->outputXMLErrorPage(-1, 'Job order is unavailable.');
    die();
}

$_SESSION['CATS']->setPipelineEntriesPerPage($entriesPerPage);

/* Get an array of the pipeline data. */
$pipelines = new Pipelines();
$pipelinesRS = $pipelines->getJobOrderPipeline($jobOrderID);

/* Format pipeline data. */
foreach ($pipelinesRS as $rowIndex => $row)
{
    if ($row['submitted'] == '1')
    {
        $pipelinesRS[$rowIndex]['highlightStyle'] = 'jobLinkSubmitted';
    }
    else if($row['isHotCandidate'] == '1')
    {
        $pipelinesRS[$rowIndex]['highlightStyle'] = 'jobLinkHot';
    }
    else
    {
        $pipelinesRS[$rowIndex]['highlightStyle'] = 'jobLinkCold';
    }

    $pipelinesRS[$rowIndex]['addedByAbbrName'] = StringUtility::makeInitialName(
        $pipelinesRS[$rowIndex]['addedByFirstName'],
        $pipelinesRS[$rowIndex]['addedByLastName'],
        LAST_NAME_MAXLEN
    );

    if ($row['attachmentPresent'] == 1)
    {
        $pipelinesRS[$rowIndex]['iconTag'] = '<img src="images/paperclip.gif" alt="" width="16" height="16" />';
    }
    else
    {
        $pipelinesRS[$rowIndex]['iconTag'] = '<img src="images/mru/blank.gif" alt="" width="16" height="16" />';
    }

    if ($row['isDuplicateCandidate'] == 1)
    {
        $pipelinesRS[$rowIndex]['iconTag'] .= '<img src="images/wf_error.gif" alt="" width="16" height="16" title="Duplicate Candidate"/>';
    }

    if($pipelinesRS[$rowIndex]['iconTag'] == '')
    {
        $pipelinesRS[$rowIndex]['iconTag'] .= '&nbsp;';
    }

    $pipelinesRS[$rowIndex]['ratingLine'] = TemplateUtility::getRatingObject(
        $pipelinesRS[$rowIndex]['ratingValue'],
        $pipelinesRS[$rowIndex]['candidateJobOrderID'],
        $sessionCookie
    );
}

/* Sort the data. */
if ($sortBy !== '' && $sortBy !== 'undefined')
{
    $sorting = array();
    foreach ($pipelinesRS as $p)
    {
        $sorting[] = $sortBy === 'lastActivity'
            ? implode(' ', array_slice(json_decode($p['lastActivity'] ?? '[]', true) ?? array(), 0, 4))
            : $p[$sortBy];
    }
    if ($sortBy == 'ratingValue')
    {
        array_multisort($sorting, $sortDirection == 'desc' ? SORT_DESC : SORT_ASC , SORT_NUMERIC, $pipelinesRS);
    }
    else
    {
        array_multisort($sorting, $sortDirection == 'desc' ? SORT_DESC : SORT_ASC , SORT_STRING, $pipelinesRS);
    }
}

$page = min($page, intdiv(max(0, count($pipelinesRS) - 1), $entriesPerPage));
$minEntry = $entriesPerPage * $page;
$maxEntry = min($minEntry + $entriesPerPage, count($pipelinesRS));

function printSortLink($field, $changeDirection = true)
{
    global $sortBy, $sortDirection;

    echo Template::escapeJsAttr($field), ', ';

    if ($changeDirection)
    {
        if ($sortBy == $field)
        {
            if ($sortDirection == 'desc' || $sortDirection == '')
            {
                echo Template::escapeJsAttr('asc');
            }
            else
            {
                echo Template::escapeJsAttr('desc');
            }
        }
        else
        {
            echo Template::escapeJsAttr('asc');
        }
    }
    else
    {
        if ($sortDirection == 'desc' || $sortDirection == '')
        {
            echo Template::escapeJsAttr('desc');
        }
        else
        {
            echo Template::escapeJsAttr('asc');
        }
    }
}

if (!eval(Hooks::get('JO_AJAX_GET_PIPELINE'))) return;

?>

<?php echo(TemplateUtility::getRatingsArrayJS()); ?>

<span id="ajaxPipelineNavigationContent" hidden>
    Showing entries <?php echo($minEntry + 1); ?> through <?php echo($maxEntry); ?> of <?php echo(count($pipelinesRS)); ?>:
    <?php if ($minEntry != 0): ?>
        &nbsp;&nbsp;<a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page - 1); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink($sortBy, false); ?>, <?php echo (int) $isPopup; ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">&lt; Previous Page</a>
    <?php endif; ?>
    <?php if ($maxEntry < count($pipelinesRS)): ?>
        &nbsp;&nbsp;<a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page + 1); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink($sortBy, false); ?>, <?php echo (int) $isPopup; ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">Next Page &gt;</a>
    <?php endif; ?>
</span>
<script type="text/javascript">
    PipelineJobOrder_setLimitDefaultVars(<?php echo Template::escapeJs($sortBy); ?>, <?php echo Template::escapeJs($sortDirection); ?>);
    document.getElementById('ajaxPipelineControl').style.display = <?php echo count($pipelinesRS) <= 15 ? "'none'" : "''"; ?>;
    document.getElementById('ajaxPipelineNavigation').replaceChildren(
        ...document.getElementById('ajaxPipelineNavigationContent').childNodes
    );
</script>
    <table class="notsortable" id="pipelineTable" width="100%">
    <tr>
        <th></th>
        <th></th>
        <th align="left" width="32" nowrap="nowrap"></th>
        <th align="left" width="62" nowrap="nowrap">
            <a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink('ratingValue'); ?>, <?php if ($isPopup) echo(1); else echo(0); ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">
                Match
            </a>
        </th>
        <th align="left" width="80" nowrap="nowrap">
            <a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink('firstName'); ?>, <?php if ($isPopup) echo(1); else echo(0); ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">
                First Name
            </a>
        </th>
        <th align="left" width="100" nowrap="nowrap">
            <a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink('lastName'); ?>, <?php if ($isPopup) echo(1); else echo(0); ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">
                Last Name
            </a>
        </th>
        <th align="left" width="40" nowrap="nowrap">
            <a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink('state'); ?>, <?php if ($isPopup) echo(1); else echo(0); ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">
                Loc
            </a>
        </th>
        <th align="left" width="60" nowrap="nowrap">
            <a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink('dateCreatedInt'); ?>, <?php if ($isPopup) echo(1); else echo(0); ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">
                Added
            </a>
        </th>
        <th align="left" width="70" nowrap="nowrap">
            <a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink('addedByAbbrName'); ?>, <?php if ($isPopup) echo(1); else echo(0); ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">
                Entered By
            </a>
        </th>
        <th align="left" width="65" nowrap="nowrap">
            <a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink('status'); ?>, <?php if ($isPopup) echo(1); else echo(0); ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">
                Status
            </a>
        </th>
        <th align="left" nowrap="nowrap">
            <a href="javascript:void(0);" onclick="PipelineJobOrder_populate(<?php echo($jobOrderID); ?>, <?php echo($page); ?>, <?php echo($entriesPerPage); ?>, <?php printSortLink('lastActivity'); ?>, <?php if ($isPopup) echo(1); else echo(0); ?>, 'ajaxPipelineTable', <?php echo Template::escapeJsAttr($sessionCookie); ?>, 'ajaxPipelineTableIndicator', <?php echo Template::escapeJsAttr($indexFile); ?>);">
                Last Activity
            </a>
        </th>
<?php if (!$isPopup): ?>
        <th align="center">Action</th>
<?php endif; ?>
    </tr>

    <?php for ($i = $minEntry; $i < $maxEntry; $i++): ?>
        <?php $pipelinesData = $pipelinesRS[$i]; $rowNumber = $i - $minEntry; ?>
        <tr class="<?php TemplateUtility::printAlternatingRowClass($rowNumber); ?>" id="pipelineRow<?php echo($rowNumber); ?>">
        	<td>
        		<input type="checkbox" id="checked_<?php echo($pipelinesData['candidateID']); ?>" name="checked" value="<?php echo($pipelinesData['candidateID']); ?>"/>
        	</td>
            <td valign="top">
                <span id="pipelineEntryOpen<?php echo($rowNumber); ?>">
                    <a href="javascript:void(0);" onclick="document.getElementById('pipelineDetails<?php echo($rowNumber); ?>').style.display = ''; document.getElementById('pipelineEntryClose<?php echo($rowNumber); ?>').style.display = ''; document.getElementById('pipelineEntryOpen<?php echo($rowNumber); ?>').style.display = 'none'; PipelineDetails_populate(<?php echo($pipelinesData['candidateJobOrderID']); ?>, 'pipelineEntryInner<?php echo($rowNumber); ?>', <?php echo Template::escapeJsAttr($sessionCookie); ?>);">
                        <img src="images/arrow_next.png" alt="" border="0" title="Show History" />
                    </a>
                </span>
                <span id="pipelineEntryClose<?php echo($rowNumber); ?>" style="display: none;">
                    <a href="javascript:void(0);" onclick="document.getElementById('pipelineDetails<?php echo($rowNumber); ?>').style.display = 'none'; document.getElementById('pipelineEntryClose<?php echo($rowNumber); ?>').style.display = 'none'; document.getElementById('pipelineEntryOpen<?php echo($rowNumber); ?>').style.display = '';">
                        <img src="images/arrow_down.png" alt="" border="0" title="Hide History"/>
                    </a>
                </span>
            </td>
            <td valign="top">
                <?php echo($pipelinesData['iconTag']); ?>
            </td>
            <td valign="top">
                <?php echo($pipelinesData['ratingLine']); ?>
            </td>
            <td valign="top">
                <a href="<?php echo Template::escapeAttr($indexFile); ?>?m=candidates&amp;a=show&amp;candidateID=<?php echo($pipelinesData['candidateID']); ?>" class="<?php echo($pipelinesData['highlightStyle']); ?>">
                    <?php echo(htmlspecialchars($pipelinesData['firstName'])); ?>
                </a>
            </td>
            <td valign="top">
                <a href="<?php echo Template::escapeAttr($indexFile); ?>?m=candidates&amp;a=show&amp;candidateID=<?php echo($pipelinesData['candidateID']); ?>" class="<?php echo($pipelinesData['highlightStyle']); ?>">
                    <?php echo(htmlspecialchars($pipelinesData['lastName'])); ?>
                </a>
            </td>
            <td valign="top" nowrap="nowrap"><?php echo(htmlspecialchars($pipelinesData['state'])); ?></td>
            <td valign="top" nowrap="nowrap"><?php echo(htmlspecialchars($pipelinesData['dateCreated'])); ?></td>
            <td valign="top" nowrap="nowrap"><?php echo(htmlspecialchars($pipelinesData['addedByAbbrName'])); ?></td>
            <td valign="top" nowrap="nowrap"><?php echo(htmlspecialchars($pipelinesData['status'])); ?></td>
            <td valign="top">
                <?php if ($lastActivity = json_decode($pipelinesData['lastActivity'] ?? 'null', true)): ?>
                    <?php list($activityDate, $activityFirstName, $activityLastName, $activityNotes, $isAutomatedActivity) = $lastActivity; ?>
                    <strong><?php echo Template::escapeHtml($activityDate . ' (' . $activityFirstName . ' ' . $activityLastName . '):'); ?></strong>
                    <?php if ($isAutomatedActivity &&
                        preg_match('/^User (?:re-applied|applied) through candidate portal\b/', $activityNotes)): ?>
                        <?php echo CATSUtility::sanitizeHtmlAllowlist(nl2br($activityNotes)); ?>
                    <?php else: ?>
                        <?php echo nl2br(TemplateUtility::highlightStatusChangeActivityNote($activityNotes)); ?>
                    <?php endif; ?>
                <?php else: ?>
                    <?php echo nl2br(Template::escapeHtml($pipelinesData['lastActivity'])); ?>
                <?php endif; ?>
            </td>
<?php if (!$isPopup): ?>
            <td align="center" nowrap="nowrap">
                <?php if ($_SESSION['CATS']->getAccessLevel('pipelines.screening') >= ACCESS_LEVEL_EDIT && !$_SESSION['CATS']->hasUserCategory('sourcer')): ?>
                    <?php if ($pipelinesData['ratingValue'] < 0): ?>
                        <a href="#" id="screenLink<?php echo($pipelinesData['candidateJobOrderID']); ?>" onclick="moImageValue<?php echo($pipelinesData['candidateJobOrderID']); ?> = 0; setRating(<?php echo($pipelinesData['candidateJobOrderID']); ?>, 0, 'moImage<?php echo($pipelinesData['candidateJobOrderID']); ?>', <?php echo Template::escapeJsAttr($sessionCookie . ' '); ?>); return false;" >
                            <img id="screenImage<?php echo($pipelinesData['candidateJobOrderID']); ?>" src="images/actions/screen.gif" width="16" height="16" class="absmiddle" alt="" border="0" title="Mark as Screened"/>
                        </a>
                    <?php else: ?>
                        <img src="images/actions/blank.gif" width="16" height="16" class="absmiddle" alt="" style="border: none;" />
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (!isset($frozen)): ?>
                    <?php if ($_SESSION['CATS']->getAccessLevel('pipelines.addActivity') >= ACCESS_LEVEL_EDIT): ?>
                        <a href="#" onclick="showPopWin(<?php echo Template::escapeJsAttr($indexFile . '?m=joborders&a=addActivity&jobOrderID=' . $jobOrderID . '&candidateID=' . $pipelinesData['candidateID']); ?>, 600, 480, null); return false;">
                            <img src="images/new_activity_inline.gif" width="16" height="16" class="absmiddle" alt="" style="border: none;" title="Log an Activity" />
                        </a>
                    <?php endif; ?>
                    <?php if ($_SESSION['CATS']->getAccessLevel('pipelines.changeStatus') >= ACCESS_LEVEL_EDIT): ?>
                        <a href="#" onclick="showPopWin(<?php echo Template::escapeJsAttr($indexFile . '?m=joborders&a=changeStatus&jobOrderID=' . $jobOrderID . '&candidateID=' . $pipelinesData['candidateID'] . '&' . http_build_query(array('pipelinePage' => $page, 'pipelineLimit' => $entriesPerPage, 'pipelineSort' => $sortBy, 'pipelineDirection' => $sortDirection))); ?>, 600, 430, null, true); return false;">
                            <img src="images/actions/edit.gif" width="16" height="16" class="absmiddle" alt="" style="border: none;"  title="Change Status" />
                        </a>
                    <?php endif; ?>
                    <?php if ($_SESSION['CATS']->getAccessLevel('pipelines.removeFromPipeline') >= ACCESS_LEVEL_DELETE): ?>
                        <form method="post" action="<?php echo Template::escapeAttr($indexFile); ?>?m=joborders&amp;a=removeFromPipeline" style="display:inline;" onsubmit="return confirm(<?php echo Template::escapeJsAttr('Remove ' . $pipelinesData['firstName'] . ' ' . $pipelinesData['lastName'] . ' from the pipeline?'); ?>)">
                            <input type="hidden" name="postback" value="postback" />
                            <input type="hidden" name="jobOrderID" value="<?php echo($jobOrderID); ?>" />
                            <input type="hidden" name="candidateID" value="<?php echo($pipelinesData['candidateID']); ?>" />
                            <input type="image" src="images/actions/delete.gif" width="16" height="16" class="absmiddle" alt="remove" style="border: none;" title="Remove from Job Order" />
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </td>
<?php endif; ?>
        </tr>
        <tr class="<?php TemplateUtility::printAlternatingRowClass($rowNumber); ?>" id="pipelineDetails<?php echo($rowNumber); ?>" style="display:none;">
            <td colspan="11">
                <center>
                    <table width="98%" border=1 class="detailsOutside" style="margin:5px;">
                        <tr>
                            <td align="left" style="padding: 6px 6px 6px 6px; background-color: white; clear: both;">
                                <div style="overflow: auto; height: 200px;" id="pipelineEntryInner<?php echo($rowNumber); ?>">
                                    <img src="images/indicator.gif" alt="" />&nbsp;&nbsp;Loading pipeline details...
                                </div>
                            </td>
                        </tr>
                    </table>
                </center>
            </td>
        </tr>
    <?php endfor; ?>
</table>
