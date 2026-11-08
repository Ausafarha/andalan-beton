<?php
require_once __DIR__.'/../../../config/database.php';
require_once __DIR__.'/../../../config/app.php';
initSession(); requireLogin();
header('Content-Type: application/json');

$outDT     = get('out_dt');
$etrDT     = get('etr_dt');
$excludeId = getInt('exclude_id');

if (!$outDT || !$etrDT) jsonResponse([], 400);
if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $outDT) ||
    !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $etrDT)) {
    jsonResponse([], 400);
}

$excludeIds = $excludeId > 0 ? [$excludeId] : [];
$busy = getBusyArmadaForRange($outDT, $etrDT, $excludeIds);
jsonResponse($busy);