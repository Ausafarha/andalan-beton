<?php
require_once __DIR__.'/../../../config/database.php';
require_once __DIR__.'/../../../config/app.php';
initSession(); requireLogin();

function renderAddressWithMap($address) {
    if (empty($address)) return '-';
    $pattern = '/(https?:\/\/maps\.google\.com\/\?q=[-?\d\.\,]+)/i';
    $replacement = '<br><a href="$1" target="_blank" class="btn btn-sm btn-outline" style="margin-top:6px;display:inline-flex;align-items:center;gap:6px;color:#2563eb;border-color:#2563eb;"><i class="fas fa-hand-pointer"></i> Klik untuk Buka Lokasi di Google Maps</a>';
    return preg_replace($pattern, $replacement, htmlspecialchars($address, ENT_QUOTES, 'UTF-8'));
}

$id  = getInt('id');
$ord = Database::fetchOne("SELECT o.*, u.name AS processed_by_name FROM orders o LEFT JOIN users u ON o.processed_by=u.id WHERE o.id=?",[$id]);
if (!$ord){setFlash('error','Pesanan tidak ditemukan.');redirect(APP_URL.'/admin-ab/modules/orders/index.php');}
$items = Database::fetchAll("SELECT oi.*, m.name AS material_name, m.unit FROM order_items oi JOIN materials m ON oi.material_id=m.id WHERE oi.order_id=?",[$id]);
$pageTitle='Detail Pesanan #'.$ord['order_number'];

// === Ambil stock_out current untuk order ini (dipakai untuk exclude saat cek bentrok) ===
$currentStockOuts   = Database::fetchAll("SELECT id, driver_name, vehicle_number FROM stock_out WHERE order_id = ?", [$id]);
$currentStockOutIds = array_column($currentStockOuts, 'id');
$currentDriver      = $currentStockOuts[0]['driver_name']    ?? '';
$currentVehicle     = $currentStockOuts[0]['vehicle_number'] ?? '';

// === Legacy fallback: kalau order belum punya duration_pp/eta/etr (data lama), hitung & simpan ===
if (empty($ord['duration_pp']) || empty($ord['estimated_finish_time']) || empty($ord['estimated_return_time'])) {
    $distKm = calcDistanceKm($ord['delivery_address']);
    if ($distKm !== null) {
        $outTime    = $ord['delivery_time'] ?: '08:00';
        $durationPP = calcDurationPP($distKm);
        $eta        = calcETA($ord['delivery_date'] ?: date('Y-m-d'), $outTime, $distKm);
        $etr        = calcETR($ord['delivery_date'] ?: date('Y-m-d'), $outTime, $distKm);
        Database::update('orders', [
            'duration_pp'           => $durationPP,
            'estimated_finish_time' => $eta,
            'estimated_return_time' => $etr,
        ], 'id = ?', [$id]);
        $ord['duration_pp']           = $durationPP;
        $ord['estimated_finish_time'] = $eta;
        $ord['estimated_return_time'] = $etr;
    }
}

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['update_status'])) {
    if (!verifyCsrf()){setFlash('error','Token tidak valid.');}
    else {
        $newStatus     = post('status');
        $adminNotes    = post('admin_notes');
        $driverName    = post('driver_name');
        $vehicleNumber = post('vehicle_number');
        $allowedStatuses = ['pending','processing','completed','rejected'];

        if (in_array($newStatus,$allowedStatuses)) {
            $user=currentUser();
            $oldStatus = $ord['status'];

            // Validasi & cek bentrok hanya saat processing/completed
            if (in_array($newStatus, ['processing', 'completed'])) {
                if (empty($driverName) || empty($vehicleNumber)) {
                    setFlash('error', 'Nama Driver dan Nomor Kendaraan wajib diisi saat memproses pengiriman pesanan.');
                    redirect(APP_URL.'/admin-ab/modules/orders/view.php?id='.$id);
                    exit;
                }

                $outDT = date('Y-m-d H:i:s', strtotime(($ord['delivery_date'] ?: date('Y-m-d')) . ' ' . ($ord['delivery_time'] ?: '08:00')));
                $etrDT = $ord['estimated_return_time'] ?: date('Y-m-d H:i:s', strtotime($outDT) + FALLBACK_DURATION_PP_MIN * 60);

                $busy = getBusyArmadaForRange($outDT, $etrDT, $currentStockOutIds);
                $busyDrivers  = array_filter(array_column($busy, 'driver_name'));
                $busyVehicles = array_filter(array_column($busy, 'vehicle_number'));

                if (in_array($driverName, $busyDrivers, true)) {
                    setFlash('error', "Driver '{$driverName}' sedang bertugas pada rentang waktu tersebut. Pilih driver lain.");
                    redirect(APP_URL.'/admin-ab/modules/orders/view.php?id='.$id);
                    exit;
                }
                if (in_array($vehicleNumber, $busyVehicles, true)) {
                    setFlash('error', "Kendaraan '{$vehicleNumber}' sedang bertugas pada rentang waktu tersebut. Pilih kendaraan lain.");
                    redirect(APP_URL.'/admin-ab/modules/orders/view.php?id='.$id);
                    exit;
                }
            }

            // 1. Potong stok & catat stock_out
            if (in_array($newStatus, ['processing', 'completed'])) {
                $orderItems = Database::fetchAll("SELECT * FROM order_items WHERE order_id = ?", [$id]);

                $alreadyProcessed = in_array($oldStatus, ['processing', 'completed']);
                if ($alreadyProcessed) {
                    foreach ($orderItems as $item) {
                        Database::query("UPDATE materials SET current_stock = current_stock + ? WHERE id = ?", [$item['quantity'], $item['material_id']]);
                    }
                    Database::delete('stock_out', 'order_id = ?', [$id]);
                }

                $hasError = false;
                foreach ($orderItems as $item) {
                    $stock = (int)Database::fetchColumn("SELECT current_stock FROM materials WHERE id = ?", [$item['material_id']]);
                    if ($stock < $item['quantity']) {
                        $matName = Database::fetchColumn("SELECT name FROM materials WHERE id = ?", [$item['material_id']]);
                        setFlash('error', "Stok {$matName} tidak mencukupi! Tersedia: {$stock}, Dibutuhkan: {$item['quantity']}");
                        $hasError = true;
                        break;
                    }
                }
                if ($hasError) {
                    redirect(APP_URL.'/admin-ab/modules/orders/view.php?id='.$id);
                    exit;
                }

                foreach ($orderItems as $item) {
                    Database::query("UPDATE materials SET current_stock = current_stock - ? WHERE id = ?", [$item['quantity'], $item['material_id']]);

                    Database::insert('stock_out', [
                        'material_id'           => $item['material_id'],
                        'order_id'              => $id,
                        'quantity'              => $item['quantity'],
                        'destination'           => $ord['delivery_address'] ?: ("Pengiriman pesanan " . $ord['order_number']),
                        'customer_name'         => $ord['customer_name'],
                        'driver_name'           => $driverName,
                        'vehicle_number'        => $vehicleNumber,
                        'notes'                 => "Otomatis dari pesanan #{$ord['order_number']}",
                        'processed_by'          => $user['id'],
                        'out_date'              => $ord['delivery_date'] ?: date('Y-m-d'),
                        'out_time'              => $ord['delivery_time'] ?: date('H:i'),
                        'delivery_date'         => $ord['delivery_date'] ?: date('Y-m-d'),
                        'duration_pp'           => $ord['duration_pp'],
                        'estimated_finish_time' => $ord['estimated_finish_time'],
                        'estimated_return_time' => $ord['estimated_return_time'],
                    ]);
                }
            }
            // 2. Rollback stok ke pending/rejected
            else if (in_array($oldStatus, ['processing', 'completed']) && in_array($newStatus, ['pending', 'rejected'])) {
                $orderItems = Database::fetchAll("SELECT * FROM order_items WHERE order_id = ?", [$id]);
                foreach ($orderItems as $item) {
                    Database::query("UPDATE materials SET current_stock = current_stock + ? WHERE id = ?", [$item['quantity'], $item['material_id']]);
                }
                Database::delete('stock_out', 'order_id = ?', [$id]);
            }

            // Update status (ETA/ETR TIDAK di-update dari form — pakai yang sudah tersimpan)
            Database::update('orders',[
                'status'=>$newStatus,
                'admin_notes'=>$adminNotes?:null,
                'processed_by'=>$user['id'],
                'processed_at'=>$newStatus!=='pending'?date('Y-m-d H:i:s'):null
            ],'id=?',[$id]);

            logActivity('update','orders',"Mengubah status pesanan {$ord['order_number']} menjadi {$newStatus}");
            setFlash('success','Status pesanan berhasil diperbarui.');
            redirect(APP_URL.'/admin-ab/modules/orders/view.php?id='.$id);
        }
    }
}

// === Ambil armada available (exclude current order's stock_out) ===
$allDrivers  = Database::fetchAll("SELECT name FROM drivers WHERE is_active = true ORDER BY name ASC");
$allVehicles = Database::fetchAll("SELECT plate_number, vehicle_type FROM vehicles WHERE is_active = true ORDER BY plate_number ASC");
$outDT = date('Y-m-d H:i:s', strtotime(($ord['delivery_date'] ?: date('Y-m-d')) . ' ' . ($ord['delivery_time'] ?: '08:00')));
$etrDT = $ord['estimated_return_time'] ?: date('Y-m-d H:i:s', strtotime($outDT) + FALLBACK_DURATION_PP_MIN * 60);
$busy  = getBusyArmadaForRange($outDT, $etrDT, $currentStockOutIds);
$busyDrivers  = array_filter(array_column($busy, 'driver_name'));
$busyVehicles = array_filter(array_column($busy, 'vehicle_number'));
// Yang sedang di-assign ke order ini tetap muncul sebagai available
$availDrivers  = array_values(array_filter($allDrivers,  fn($d) => !in_array($d['name'],         $busyDrivers,  true) || $d['name']         === $currentDriver));
$availVehicles = array_values(array_filter($allVehicles, fn($v) => !in_array($v['plate_number'], $busyVehicles, true) || $v['plate_number'] === $currentVehicle));

// === WA blast ===
$waUrl = '';
if (!empty($ord['estimated_finish_time'])
    && !empty($ord['customer_phone'])
    && in_array($ord['status'], ['processing', 'completed'])) {

    $phone = preg_replace('/[^0-9]/', '', $ord['customer_phone']);
    if (str_starts_with($phone, '0')) $phone = '62' . substr($phone, 1);
    elseif (str_starts_with($phone, '8')) $phone = '62' . $phone;

    $etaDate  = formatDate(date('Y-m-d', strtotime($ord['estimated_finish_time'])));
    $etaTime  = date('H:i', strtotime($ord['estimated_finish_time']));
    $etrTime  = !empty($ord['estimated_return_time']) ? date('H:i', strtotime($ord['estimated_return_time'])) : '-';
    $driverWa = $currentDriver ?: 'Driver';
    $platWa   = $currentVehicle ?: '-';

    $waMsg = "Halo *{$ord['customer_name']}*,%0A%0A"
           . "Pesanan *{$ord['order_number']}* sedang menuju lokasi Anda.%0A%0A"
           . "🚚 Driver: *{$driverWa}*%0A"
           . "🚛 Kendaraan: *{$platWa}*%0A"
           . "📍 Estimasi Tiba (ETA): *{$etaDate} jam {$etaTime}*%0A"
           . "🏠 Armada diperkirakan balik PT jam *{$etrTime}*%0A"
           . "📍 Tujuan: {$ord['delivery_address']}%0A%0A"
           . "Balas pesan ini kalau ada perubahan atau kendala.%0A"
           . "Terima kasih 🙏";

    $waUrl = "https://wa.me/{$phone}?text={$waMsg}";
}

include __DIR__.'/../../partials/head.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<div class="admin-wrapper">
<?php include __DIR__.'/../../partials/sidebar.php'; ?>
<div class="main-content">
<?php include __DIR__.'/../../partials/topbar.php'; ?>
<div class="page-body">

<div class="flex-between mb-20">
  <div>
    <a href="<?=APP_URL?>/admin-ab/modules/orders/index.php" class="btn btn-ghost btn-sm" style="margin-bottom:8px;"><i class="fas fa-arrow-left"></i> Kembali</a>
    <h2 style="font-size:20px;font-weight:800;">Pesanan <?=htmlspecialchars($ord['order_number'])?></h2>
  </div>
  <div style="display:flex;gap:10px;align-items:center;">
    <?php if(in_array($ord['status'], ['processing', 'completed'])): ?>
      <a href="<?=APP_URL?>/admin-ab/modules/stock_out/print_sj.php?type=order&id=<?=$ord['id']?>" target="_blank" class="btn btn-secondary"><i class="fas fa-print"></i> Cetak Surat Jalan</a>
    <?php endif; ?>
    <?=orderStatusLabel($ord['status'])?>
  </div>
</div>

<div class="grid" style="grid-template-columns:2fr 1fr;gap:20px;">
  <!-- Order Details -->
  <div>
    <div class="card mb-20">
      <div class="card-header"><div class="card-title"><i class="fas fa-user" style="margin-right:8px;"></i>Informasi Pemesan</div></div>
      <div class="card-body">
        <div class="grid grid-2" style="gap:16px;">
          <div><div style="font-size:12px;color:var(--text-muted);margin-bottom:4px;">Nama Pemesan</div><div style="font-weight:700;"><?=htmlspecialchars($ord['customer_name'])?></div></div>
          <div><div style="font-size:12px;color:var(--text-muted);margin-bottom:4px;">Nomor HP</div><div style="font-weight:600;"><a href="tel:<?=htmlspecialchars($ord['customer_phone'])?>"><?=htmlspecialchars($ord['customer_phone'])?></a></div></div>
          <?php if($ord['customer_email']):?><div><div style="font-size:12px;color:var(--text-muted);margin-bottom:4px;">Email</div><div style="font-weight:600;"><?=htmlspecialchars($ord['customer_email'])?></div></div><?php endif;?>
          <div><div style="font-size:12px;color:var(--text-muted);margin-bottom:4px;">Tanggal Pesan</div><div style="font-weight:600;"><?=formatDateTime($ord['created_at'])?></div></div>
          <div>
            <div style="font-size:12px;color:var(--text-muted);margin-bottom:4px;">Jadwal Pengiriman</div>
            <div style="font-weight:700;color:var(--brand-600);">
              <?= !empty($ord['delivery_date']) ? date('d M Y', strtotime($ord['delivery_date'])) : '-' ?>
              <?= !empty($ord['delivery_time']) ? ' Pukul ' . date('H:i', strtotime($ord['delivery_time'])) : ' (Jam belum diatur)' ?>
            </div>
          </div>
        </div>
        <div style="margin-top:16px;">
          <div style="font-size:12px;color:var(--text-muted);margin-bottom:4px;">Alamat Pengiriman</div>
          <div style="font-weight:600;line-height:1.5;"><?=nl2br(renderAddressWithMap($ord['delivery_address']))?></div>
        </div>

        <?php
        preg_match('/maps\.google\.com\/\?q=(-?\d+\.\d+),(-?\d+\.\d+)/', $ord['delivery_address'], $matches);
        $hasCoords = !empty($matches[1]) && !empty($matches[2]);
        ?>
        <?php if ($hasCoords): ?>
        <div style="margin-top:16px;">
          <div style="font-size:12px;color:var(--text-muted);margin-bottom:6px;">Visual Lokasi Pengiriman</div>
          <div id="view-map" style="height:220px; border-radius:8px; border:1px solid var(--border);"></div>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', function() {
            const lat = <?= $matches[1] ?>;
            const lng = <?= $matches[2] ?>;
            const viewMap = L.map('view-map').setView([lat, lng], 14);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png').addTo(viewMap);
            L.marker([lat, lng]).addTo(viewMap).bindPopup('Lokasi Pengiriman').openPopup();
        });
        </script>
        <?php endif; ?>
        <?php if($ord['notes']):?><div style="margin-top:12px;padding:12px;background:var(--bg-muted);border-radius:8px;"><div style="font-size:12px;color:var(--text-muted);margin-bottom:4px;">Catatan Pelanggan</div><div style="font-size:13.5px;"><?=nl2br(htmlspecialchars($ord['notes']))?></div></div><?php endif;?>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><div class="card-title"><i class="fas fa-boxes" style="margin-right:8px;"></i>Item Pesanan</div></div>
      <div class="card-body" style="padding:0;">
        <?php if(empty($items)):?>
          <div class="empty-state" style="padding:30px;"><div class="empty-state-title">Tidak ada item</div></div>
        <?php else:?>
          <div class="table-responsive">
            <table class="table">
              <thead><tr><th>Material</th><th>Jumlah</th><th>Harga</th><th>Subtotal</th></tr></thead>
              <tbody>
                <?php foreach($items as $item):?>
                <tr>
                  <td style="font-weight:600;"><?=htmlspecialchars($item['material_name'])?></td>
                  <td><?=formatNumber($item['quantity'])?> <?=$item['unit']?></td>
                  <td><?=formatRupiah($item['price_per_unit'])?></td>
                  <td style="font-weight:700;"><?=formatRupiah($item['subtotal'])?></td>
                </tr>
                <?php endforeach;?>
              </tbody>
            </table>
          </div>
          <div style="padding:16px 20px;text-align:right;border-top:1px solid var(--border);">
            <span style="font-size:14px;color:var(--text-muted);">Total Pesanan: </span>
            <strong style="font-size:20px;color:var(--brand-600);"><?=formatRupiah($ord['total_amount'])?></strong>
          </div>
        <?php endif;?>
      </div>
    </div>
  </div>

  <!-- Status Update & Pengiriman -->
  <div>
    <div class="card mb-20">
      <div class="card-header"><div class="card-title">Status & Pengiriman</div></div>
      <div class="card-body">

      <?php if(!empty($ord['duration_pp']) && !empty($ord['estimated_finish_time']) && !empty($ord['estimated_return_time'])): 
    // Hitung "Selesai bongkar" dari data yang tersimpan
    $outTimeVal     = $ord['delivery_time'] ?: '08:00';
    $outDateVal     = $ord['delivery_date'] ?: date('Y-m-d');
    $outTs          = strtotime("$outDateVal $outTimeVal");
    $etaTs          = strtotime($ord['estimated_finish_time']);
    $etrTs          = strtotime($ord['estimated_return_time']);
    $travelSec      = max(0, $etaTs - $outTs);
    $selesaiBongkarTs = $etrTs - $travelSec - (WASH_BUFFER_MIN * 60);
    $selesaiBongkar   = date('Y-m-d H:i:s', $selesaiBongkarTs);
?>
<div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:12px 14px;margin-bottom:16px;font-size:12.5px;">
  <div style="font-weight:700;color:#0369a1;margin-bottom:8px;"><i class="fas fa-calculator"></i> Perhitungan Otomatis</div>
  <div style="display:grid;grid-template-columns:auto 1fr;gap:4px 12px;align-items:center;">
    <div><strong>Durasi PP:</strong></div>
    <div><?= floor($ord['duration_pp']/60) > 0 ? floor($ord['duration_pp']/60).' jam ' : '' ?><?= $ord['duration_pp']%60 ?> menit</div>
    <div><strong>📤 Berangkat:</strong></div>
    <div><span style="background:#e0e7ff;color:#3730a3;padding:2px 6px;border-radius:4px;font-weight:600;"><?= date('H:i', $outTs) ?></span> <small style="color:var(--text-muted);"><?= date('d M', $outTs) ?></small></div>
    <div><strong>📍 ETA (tiba proyek):</strong></div>
    <div><span style="background:#dbeafe;color:#1e40af;padding:2px 6px;border-radius:4px;font-weight:600;"><?= date('H:i', $etaTs) ?></span> <small style="color:var(--text-muted);"><?= date('d M', $etaTs) ?></small></div>
    <div><strong>🏗️ Selesai bongkar/cor:</strong></div>
    <div><span style="background:#fef3c7;color:#92400e;padding:2px 6px;border-radius:4px;font-weight:600;"><?= date('H:i', $selesaiBongkarTs) ?></span> <small style="color:var(--text-muted);"><?= date('d M', $selesaiBongkarTs) ?></small></div>
    <div><strong>🏠 ETR (tiba PT):</strong></div>
    <div><span style="background:#d1fae5;color:#065f46;padding:2px 6px;border-radius:4px;font-weight:600;"><?= date('H:i', $etrTs) ?></span> <small style="color:var(--text-muted);"><?= date('d M', $etrTs) ?></small></div>
  </div>
</div>
<?php endif; ?>
        <form method="POST">
          <?=csrfField()?>
          <input type="hidden" name="update_status" value="1">
          <div class="form-group">
            <label class="form-label">Status Pesanan</label>
            <select name="status" class="form-control" id="order-status-select">
              <?php foreach(['pending'=>'⏳ Menunggu','processing'=>'🔄 Diproses','completed'=>'✅ Selesai','rejected'=>'❌ Ditolak'] as $val=>$lbl):?>
                <option value="<?=$val?>" <?=$ord['status']===$val?'selected':''?>><?=$lbl?></option>
              <?php endforeach;?>
            </select>
          </div>

          <div id="driver-info-section" style="padding:12px;background:var(--bg-muted);border-radius:8px;margin-bottom:16px;">
            <div style="font-size:12.5px;font-weight:700;margin-bottom:8px;color:var(--brand-600);"><i class="fas fa-truck"></i> Penugasan Armada</div>
            <div style="font-size:11.5px;color:var(--text-muted);margin-bottom:10px;">
              <i class="fas fa-info-circle"></i> Hanya armada <strong>tersedia</strong> pada rentang waktu ini yang bisa dipilih.
            </div>

            <div class="form-group mb-10">
              <label class="form-label" style="font-size:12px;">Pilih Driver <span>*</span></label>
              <select name="driver_name" class="form-control">
                <option value="">-- Pilih Supir --</option>
                <?php foreach($availDrivers as $d): ?>
                  <option value="<?= htmlspecialchars($d['name']) ?>" <?= $currentDriver === $d['name'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-group mb-0">
              <label class="form-label" style="font-size:12px;">Pilih Kendaraan <span>*</span></label>
              <select name="vehicle_number" class="form-control text-mono">
                <option value="">-- Pilih Kendaraan --</option>
                <?php foreach($availVehicles as $v): ?>
                  <option value="<?= htmlspecialchars($v['plate_number']) ?>" <?= $currentVehicle === $v['plate_number'] ? 'selected' : '' ?>><?= htmlspecialchars($v['plate_number']) ?> (<?= htmlspecialchars($v['vehicle_type']) ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Catatan Admin</label>
            <textarea name="admin_notes" class="form-control" rows="3" placeholder="Catatan internal..."><?=htmlspecialchars($ord['admin_notes']??'')?></textarea>
          </div>

          <button type="submit" class="btn btn-primary w-100"><i class="fas fa-save"></i> Perbarui Status</button>
        </form>

        <?php if ($waUrl): ?>
        <div style="margin-top:16px;padding-top:16px;border-top:1px dashed var(--border);">
          <div style="font-size:12.5px;font-weight:600;color:var(--text-muted);margin-bottom:8px;">
            <i class="fas fa-paper-plane"></i> Kirim info ke customer:
          </div>
          <a href="<?= htmlspecialchars($waUrl) ?>" target="_blank"
             class="btn btn-lg w-100"
             style="background:#25d366;color:white;border-color:#25d366;font-weight:700;">
            <i class="fab fa-whatsapp"></i> Kirim ETA & ETR via WA
          </a>
          <small style="color:var(--text-muted);font-size:11px;display:block;margin-top:6px;text-align:center;">
            Buka WA Web/App dengan pesan siap kirim
          </small>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <div class="card-header"><div class="card-title">Riwayat</div></div>
      <div class="card-body">
        <div style="font-size:13px;color:var(--text-secondary);">
          <div style="margin-bottom:12px;"><strong>Dibuat:</strong><br><?=formatDateTime($ord['created_at'])?></div>
          <?php if($ord['processed_at']):?>
          <div style="margin-bottom:12px;"><strong>Diproses:</strong><br><?=formatDateTime($ord['processed_at'])?><br>oleh: <?=htmlspecialchars($ord['processed_by_name']??'-')?></div>
          <?php endif;?>
          <?php if($ord['admin_notes']):?>
          <div><strong>Catatan Admin:</strong><br><em><?=nl2br(htmlspecialchars($ord['admin_notes']))?></em></div>
          <?php endif;?>
        </div>
      </div>
    </div>
  </div>
</div>
</div>
<?php include __DIR__.'/../../partials/footer.php'; ?>