<?php
$con = $op['conversion'];
$totals = $con['totals'];
$labels = array('interviews'=>'Interviews','offers'=>'Offers','placements'=>'Placements');
$rate = fn($row,$key) => $row['eligible'] > 0 ? number_format(100*$row['converted_'.$key]/$row['eligible'],1).'% ('.$row['converted_'.$key].' of '.$row['eligible'].')' : 'N/A (0 completed periods)';
$localDate = fn($date) => $date === null ? '—' : date('Y-m-d H:i',strtotime($date)+(int) ($con['timeZoneOffset']*3600));
?>
<section class="card mb-2" aria-labelledby="conversion-title">
<h2 id="conversion-title" class="card-header h5 mb-0">Candidate Progress &amp; Conversion</h2>
<div class="card-body p-2">
<p class="small mb-1">See how candidates submitted during the selected period progressed to interview, offer and placement.</p>
<p class="small text-body-secondary mb-2">Submitted <?php echo $e($f['start'].' to '.$f['end']); ?> · updated <?php echo $e($localDate($con['cutoff'])); ?>.</p>
<?php if (!$con['available']): ?><p role="status">N/A — candidate and vacancy reports are not available with your access.</p><?php else: ?>
<div class="row g-2 mb-2" aria-label="Recruitment performance summary">
<?php foreach (array('submissions'=>'Candidates submitted')+$labels as $key=>$label): ?>
<div class="col-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small"><?php echo $label; ?></div><div class="h4 mb-0" data-conversion-total="<?php echo $key; ?>"><?php echo $totals[$key]; ?></div></div></div>
<?php endforeach; ?>
</div>
<p class="small mb-2"><a href="<?php echo Template::escapeAttr($url(array('progress'=>'eligible','page'=>'1'))); ?>"><?php echo $totals['eligible']; ?> completed 90 days</a> · <a href="<?php echo Template::escapeAttr($url(array('progress'=>'progressing','page'=>'1'))); ?>"><?php echo $totals['progressing']; ?> still progressing</a>.</p>
<div class="table-responsive"><table class="table table-sm mb-2" aria-label="Submission conversion rates"><thead><tr><th>Conversion within 90 days</th><th>Rate and count</th></tr></thead><tbody>
<?php foreach ($labels as $key=>$label): ?><tr><th scope="row" class="fw-normal">Submission to <?php echo $key==='interviews'?'interview':($key==='offers'?'offer':'placement'); ?></th><td><a href="<?php echo Template::escapeAttr($url(array('progress'=>$key,'page'=>'1'))); ?>"><?php echo $e($rate($totals,$key)); ?></a></td></tr><?php endforeach; ?>
</tbody></table></div>
<p class="small mb-2">Rates exclude submissions still within their first 90 days.<?php if (!$totals['eligible']): ?> Choose earlier submission dates to view completed conversion rates.<?php endif; ?></p>
<div class="row g-2">
<section class="col-12 col-xl-6" aria-label="Recruitment progress"><h3 class="h6">Recruitment progress</h3>
<?php $chart=Charts::comparison('Recruitment progress within 90 days',array('Candidates submitted','Interviews','Offers','Placements'),array_map(fn($key)=>$totals[$key],array('submissions','interviews','offers','placements')),'Progress within 90 days, including recent submissions.'); $chart['datasets'][0]['label']='Candidates and vacancies'; echo Charts::render('conversion-progress',$chart); ?>
</section>
<section class="col-12 col-xl-6" aria-label="Recruitment progress over time"><h3 class="h6">Recruitment progress over time</h3>
<?php echo Charts::render('conversion-trend',Charts::candidateConversion($con['months'],true));
$activeMonths=count(array_filter($con['months'],fn($row)=>$row['submissions']>0));
if ($activeMonths>0 && 2*$activeMonths<count($con['months'])): ?>
<p class="small text-body-secondary mb-0">Submissions were recorded in <?php echo $activeMonths; ?> of <?php echo count($con['months']); ?> months. Months without submissions remain shown.</p>
<?php endif; ?>
</section></div>
<p class="small mb-2">Conversion rates reflect recorded recruitment activity. Small numbers and different types of vacancies can affect comparisons.</p>
<?php $comparisonPages=1; foreach (array('recruiter'=>'Recruiter performance','desk'=>'Desk performance') as $dimension=>$heading):
$groupPager=new Pager(count($con['groups'][$dimension]),10,(int) $f['comparisonPage']);
$rows=array_slice($con['groups'][$dimension],$groupPager->getThisPageStartRow(),10,true);
$comparisonPages=max($comparisonPages,$groupPager->getTotalPages()); ?>
<section class="mb-3" aria-label="<?php echo $heading; ?>"><h3 class="h6"><?php echo $heading; ?></h3>
<?php if ($dimension==='recruiter'): ?><p class="small mb-2">Recruiter comparisons are based on the recruiter currently assigned to each vacancy.</p>
<?php else: ?><p class="small mb-2">Based on the vacancy’s current Desk.</p><?php endif; ?>
<?php echo Charts::render('conversion-'.$dimension,Charts::candidateConversion($rows),true); ?>
<div class="table-responsive"><table class="table table-sm table-striped align-middle" aria-label="<?php echo $heading; ?> counts and rates"><thead><tr><th><?php echo ucfirst($dimension); ?></th><th>Submitted</th><th>Full 90 days</th><th>To interview</th><th>To offer</th><th>To placement</th></tr></thead><tbody>
<?php foreach ($rows as $id=>$row): ?><tr><th scope="row" class="fw-normal"><a href="<?php echo Template::escapeAttr($url(array($dimension=>(string) $id,'page'=>'1','progress'=>'all'))); ?>"><?php echo $e($row['name']); ?></a></th><td><?php echo $row['submissions']; ?></td><td><?php echo $row['eligible']; ?></td>
<?php foreach ($labels as $key=>$label): ?><td><a href="<?php echo Template::escapeAttr($url(array($dimension=>(string) $id,'progress'=>$key,'page'=>'1'))); ?>"><?php echo $e($rate($row,$key)); ?></a></td><?php endforeach; ?></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="6">No submissions match your selection.</td></tr><?php endif; ?>
</tbody></table></div>
</section><?php endforeach; ?>
<nav class="small d-flex gap-2 mb-2" aria-label="Conversion comparison pages">
<?php if ((int) $f['comparisonPage']>1): ?><a href="<?php echo Template::escapeAttr($url(array('comparisonPage'=>min((int) $f['comparisonPage']-1,$comparisonPages)))); ?>">Previous comparisons</a><?php endif; ?>
<?php if ((int) $f['comparisonPage']<$comparisonPages): ?><a href="<?php echo Template::escapeAttr($url(array('comparisonPage'=>(int) $f['comparisonPage']+1))); ?>">Next comparisons</a><?php endif; ?>
</nav>
<details id="conversion-about" class="small mb-2"><summary>About these figures</summary><div class="mt-1">
<p class="mb-1">Each candidate’s first submission to a vacancy starts 90 days of follow-up. Rates use only submissions with a completed 90-day period at the update time above. Outcome counts include recent submissions; rate counts exclude them. Skipped stages stay absent. Full and Closed vacancies remain included.</p>
<p class="mb-1">After 90 days: <?php foreach ($labels as $key=>$label): ?><?php echo $totals['late_'.$key].' '.strtolower($label); ?><?php echo $key==='placements'?'.':' · '; ?><?php endforeach; ?> <a href="<?php echo Template::escapeAttr($url(array('progress'=>'late','page'=>'1'))); ?>">View later progress</a>. Later outcomes stay visible and do not change the 90-day rates.</p>
<?php if ($totals['undated']): ?><p class="mb-1"><?php echo $totals['undated']; ?> submissions have missing historical dates and cannot be included in a reporting period. This count covers all dates within your selected Desk and recruiter access.</p><?php endif; ?>
<p class="mb-0">The selected dates refer to submissions, so subsequent progress may fall outside that period. Dates use your report time offset (<?php echo $e($con['timeZoneOffset']); ?> hours from system time). Record deletion or access changes can change historical totals.</p>
</div></details>
<?php endif; ?></div></section>
<?php if ($con['available']): ?>
<section class="card" aria-labelledby="conversion-records"><h2 id="conversion-records" class="card-header h6 mb-0">View candidates and vacancies</h2><div class="card-body p-2">
<nav class="d-flex flex-wrap gap-2 mb-2" aria-label="Candidate progress selections">
<?php foreach (array('all'=>'All submissions','eligible'=>'Full 90 days','progressing'=>'Still progressing','interviews'=>'Converted to interview','offers'=>'Converted to offer','placements'=>'Converted to placement','late'=>'Later progress') as $key=>$label): ?><a class="btn btn-sm <?php echo $key===$f['progress']?'btn-success':'btn-outline-secondary'; ?>" <?php if ($key===$f['progress']) echo 'aria-current="page"'; ?> href="<?php echo Template::escapeAttr($url(array('progress'=>$key,'page'=>'1'))); ?>"><?php echo $label; ?></a><?php endforeach; ?></nav>
<p class="small mb-2">Conversion selections match the rate counts above. Dates show the first recorded progress after submission, including later outcomes. Open a candidate or vacancy to inspect recruitment progress and History.</p>
<div class="table-responsive"><table class="table table-sm table-striped" aria-label="Candidate conversion details"><thead><tr><th>Candidate</th><th>Vacancy</th><th>Submitted</th><th>Interview</th><th>Offer</th><th>Placement</th><th>Follow-up</th><th>Current Desk</th></tr></thead><tbody>
<?php foreach ($con['details'] as $row): ?><tr>
<td><a href="<?php echo Template::escapeAttr(CATSUtility::getIndexName().'?m=candidates&a=show&candidateID='.(int) $row['candidateID']); ?>" target="_blank" rel="noopener"><?php echo $e($row['title']); ?></a></td>
<td><a href="<?php echo Template::escapeAttr(CATSUtility::getIndexName().'?m=joborders&a=show&jobOrderID='.(int) $row['jobID']); ?>" target="_blank" rel="noopener"><?php echo $e($row['jobTitle']); ?></a></td>
<?php foreach (array('submitted','interviews','offers','placements') as $key): ?><td><?php echo $e($localDate($row[$key])); ?><?php if (!empty($row['late_'.$key])): ?><span class="d-block small">After 90 days</span><?php endif; ?></td><?php endforeach; ?>
<td><?php echo $row['eligible']?'Full 90 days':'Still progressing'; ?></td><td><?php echo $e($row['deskName']); ?></td></tr><?php endforeach; ?>
<?php if (!$con['details']): ?><tr><td colspan="8">No submissions match this selection.</td></tr><?php endif; ?>
</tbody></table></div>
<nav class="small d-flex gap-2" aria-label="Candidate conversion pages"><span><?php echo $con['pager']->getTotalRows(); ?> submissions · page <?php echo $con['pager']->getCurrentPage(); ?> of <?php echo $con['pager']->getTotalPages(); ?></span>
<?php if ($con['pager']->getCurrentPage()>1): ?><a href="<?php echo Template::escapeAttr($url(array('page'=>$con['pager']->getCurrentPage()-1))); ?>">Previous candidates</a><?php endif; ?>
<?php if ($con['pager']->getCurrentPage()<$con['pager']->getTotalPages()): ?><a href="<?php echo Template::escapeAttr($url(array('page'=>$con['pager']->getCurrentPage()+1))); ?>">Next candidates</a><?php endif; ?>
</nav></div></section><?php endif; ?>
