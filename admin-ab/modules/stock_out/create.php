<?php
require_once __DIR__.'/../../../config/database.php';
require_once __DIR__.'/../../../config/app.php';
initSession(); requireLogin();
$pageTitle='Catat Barang Keluar Manual'; $errors=[];
$user=currentUser();

$materials = Database::fetchAll("SELECT id,name,unit,current_stock FROM materials WHERE type = 'product' AND is_active=true ORDER BY name");
$drivers   = Database::fetchAll("SELECT name FROM drivers WHERE is_active = true ORDER BY name ASC");
$vehicles  = Database::fetchAll("SELECT plate_number, vehicle_type FROM vehicles WHERE is_active = true ORDER BY plate_number ASC");

$data = [
    'material_id'     => '',
    'quantity'        => '',
    'destination'     => '',
    'customer_name'   => '',
    'customer_phone'  => '',
    'driver_name'     => '',
    'vehicle_number'  => '',
    'notes'           => '',
    'out_date'        => date('Y-m-d'),
    'out_time'        => date('H:i'),
    'override_unload' => UNLOAD_BUFFER_MIN,
];

if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!verifyCsrf()) { $errors[]='Token tidak valid.'; }
    else {
        $data = [
            'material_id'     => postInt('material_id'),
            'quantity'        => postInt('quantity'),
            'destination'     => post('destination') ?: null,
            'customer_name'   => post('customer_name') ?: null,
            'driver_name'     => post('driver_name') ?: null,
            'vehicle_number'  => post('vehicle_number') ?: null,
            'customer_phone'  => post('customer_phone') ?: null,
            'notes'           => post('notes') ?: null,
            'out_date'        => post('out_date') ?: date('Y-m-d'),
            'out_time'        => post('out_time') ?: date('H:i'),
            'override_unload' => post('override_unload') !== '' ? max(1, min(180, postInt('override_unload'))) : UNLOAD_BUFFER_MIN,
        ];

        if (!$data['material_id'])          $errors[]='Pilih material.';
        if ($data['quantity']<=0)           $errors[]='Jumlah harus lebih dari 0.';
        if (empty($data['driver_name']))    $errors[]='Nama driver wajib diisi.';
        if (empty($data['vehicle_number'])) $errors[]='Nomor kendaraan wajib diisi.';

        // Cek stok
        if ($data['material_id'] && $data['quantity']>0) {
            $stock=(int)Database::fetchColumn("SELECT current_stock FROM materials WHERE id=?",[$data['material_id']]);
            if ($data['quantity']>$stock) $errors[]="Stok tidak mencukupi. Tersedia: {$stock}";
        }

        $distanceKm = $durationPP = $eta = $etr = null;
        $coords = extractCoordsFromAddress($data['destination']);

        if (!$coords) {
            $errors[] = 'Lokasi tujuan belum ditandai di peta. Klik peta untuk menandai titik pengiriman.';
        } else {
            $distanceKm = calcDistanceKm($data['destination']);
            $durationPP = calcDurationPP($distanceKm, $data['override_unload']);
            $eta        = calcETA($data['out_date'], $data['out_time'], $distanceKm, $data['override_unload']);
            $etr        = calcETR($data['out_date'], $data['out_time'], $distanceKm, $data['override_unload']);

            $outDT = date('Y-m-d H:i:s', strtotime("{$data['out_date']} {$data['out_time']}"));
            $busy  = getBusyArmadaForRange($outDT, $etr);
            $busyDrivers  = array_filter(array_column($busy, 'driver_name'));
            $busyVehicles = array_filter(array_column($busy, 'vehicle_number'));

            if (in_array($data['driver_name'], $busyDrivers, true)) {
                $errors[] = "Driver '{$data['driver_name']}' sedang bertugas pada rentang waktu tersebut. Pilih driver lain.";
            }
            if (in_array($data['vehicle_number'], $busyVehicles, true)) {
                $errors[] = "Kendaraan '{$data['vehicle_number']}' sedang bertugas pada rentang waktu tersebut. Pilih kendaraan lain.";
            }
        }

        if (empty($errors)) {
            $insertData = [
                'material_id'           => $data['material_id'],
                'quantity'              => $data['quantity'],
                'destination'           => $data['destination'],
                'customer_name'         => $data['customer_name'],
                'driver_name'           => $data['driver_name'],
                'vehicle_number'        => $data['vehicle_number'],
                'customer_phone'        => $data['customer_phone'],
                'notes'                 => $data['notes'],
                'out_date'              => $data['out_date'],
                'out_time'              => $data['out_time'],
                'delivery_date'         => $data['out_date'],
                'duration_pp'           => $durationPP,
                'estimated_finish_time' => $eta,
                'estimated_return_time' => $etr,
                'processed_by'          => $user['id'],
                'order_id'              => null,
            ];
            $newStockOutId = Database::insert('stock_out',$insertData);

            Database::query("UPDATE materials SET current_stock = current_stock - ? WHERE id = ?", [$data['quantity'], $data['material_id']]);

            $matName=Database::fetchColumn("SELECT name FROM materials WHERE id=?", [$data['material_id']]);
            logActivity('create','stock_out',"Mencatat barang keluar manual: {$matName} sebanyak {$data['quantity']}");
            setFlash('success','Data barang keluar manual berhasil dicatat. ETA & ETR dihitung otomatis.');
            redirect(APP_URL.'/admin-ab/modules/stock_out/edit.php?id='.$newStockOutId);
        }
    }
}
include __DIR__.'/../../partials/head.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<div class="admin-wrapper">
<?php include __DIR__.'/../../partials/sidebar.php'; ?>
<div class="main-content">
<?php include __DIR__.'/../../partials/topbar.php'; ?><div class="page-body">
<div class="mb-20">
    <a href="<?=APP_URL?>/admin-ab/modules/stock_out/index.php" class="btn btn-ghost btn-sm" style="margin-bottom:8px;"><i class="fas fa-arrow-left"></i> Kembali</a>
    <h2 style="font-size:20px;font-weight:800;">Catat Barang Keluar Manual (Non-Pesanan)</h2>
    <p style="color:var(--text-muted);font-size:13px;margin-top:4px;">Khusus pengeluaran di luar sistem pesanan (sampel, keperluan operasional, dll).</p>
</div>

<?php foreach($errors as $e):?><div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?=htmlspecialchars($e)?></div><?php endforeach;?>

<div class="card">
  <div class="card-header"><div class="card-title">Form Distribusi Manual</div></div>
  <div class="card-body">
    <form method="POST" id="manual-stock-form">
      <?=csrfField()?>

      <div class="grid" style="grid-template-columns: 1fr 1fr; gap: 28px;">

        <!-- ============ KIRI: DATA UTAMA ============ -->
        <div>
          <div class="grid grid-2" style="gap:12px;">
            <div class="form-group mb-10">
              <label class="form-label">Material <span>*</span></label>
              <select name="material_id" class="form-control" required id="mat-out">
                <option value="">-- Pilih Material --</option>
                <?php foreach($materials as $m):?>
                <option value="<?=$m['id']?>" data-unit="<?=htmlspecialchars($m['unit'])?>" <?=$data['material_id']==$m['id']?'selected':''?>><?=htmlspecialchars($m['name'])?> (<?=$m['unit']?>)</option>
                <?php endforeach;?>
              </select>
            </div>
            <div class="form-group mb-10">
              <label class="form-label">Jumlah <span>*</span></label>
              <input type="number" name="quantity" class="form-control" value="<?=$data['quantity']?>" min="1" required placeholder="0">
            </div>
          </div>

          <div id="stock-info" style="display:none;padding:8px 12px;background:var(--info-bg);border-radius:6px;font-size:12.5px;margin-bottom:12px;border:1px solid var(--brand-200);">
            <i class="fas fa-info-circle" style="color:var(--brand-600);"></i> Stok tersedia: <strong id="stock-val">-</strong>
          </div>

          <div class="form-group">
            <label class="form-label">Tujuan/Proyek <span>*</span></label>
            <textarea name="destination" id="destination" class="form-control" rows="2" required placeholder="Alamat lengkap tujuan..."><?=htmlspecialchars($data['destination']??'')?></textarea>
          </div>

          <div class="form-group">
            <label class="form-label"><i class="fas fa-map-marker-alt" style="color:#ef4444;"></i> Klik Peta untuk Tandai Lokasi <span>*</span></label>
            <div id="so-map" style="height:200px; border-radius:8px; border:1px solid var(--border);"></div>
            <small style="color:var(--text-muted);font-size:11px;display:block;margin-top:4px;"><i class="fas fa-info-circle"></i> Jarak & durasi PP dihitung otomatis.</small>
          </div>

          <div class="grid grid-2" style="gap:12px;">
            <div class="form-group mb-10">
              <label class="form-label">Tgl. Kirim <span>*</span></label>
              <input type="date" name="out_date" id="out_date" class="form-control" value="<?=$data['out_date']?>" required>
            </div>
            <div class="form-group mb-10">
              <label class="form-label">Jam Kirim <span>*</span></label>
              <input type="time" name="out_time" id="out_time" class="form-control" value="<?= htmlspecialchars($data['out_time'] ?? date('H:i')) ?>" required>
            </div>
          </div>

          <div class="form-group mb-0">
            <label class="form-label">Waktu Bongkar/Cor (menit)</label>
            <input type="number" name="override_unload" id="override_unload" class="form-control" value="<?=(int)$data['override_unload']?>" min="1" max="180">
            <small style="color:var(--text-muted);font-size:11px;display:block;margin-top:4px;"><i class="fas fa-info-circle"></i> Default <?= UNLOAD_BUFFER_MIN ?> menit.</small>
          </div>
        </div>

        <!-- ============ KANAN: PREVIEW + PENERIMA + ARMADA ============ -->
        <div>
          <div id="preview-box" style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:12px 14px;margin-bottom:16px;font-size:12.5px;">
            <div style="font-weight:700;color:#0369a1;margin-bottom:8px;"><i class="fas fa-calculator"></i> Preview Perhitungan</div>
            <div id="preview-content" style="color:var(--text-secondary);">
              <em>Klik peta + isi tanggal & jam untuk melihat perhitungan.</em>
            </div>
          </div>

          <div class="grid grid-2" style="gap:12px;">
            <div class="form-group mb-10">
              <label class="form-label">Nama Penerima</label>
              <input type="text" name="customer_name" class="form-control" value="<?=htmlspecialchars($data['customer_name']??'')?>" placeholder="Nama penerima">
            </div>
            <div class="form-group mb-10">
              <label class="form-label">No. HP Penerima</label>
              <input type="tel" name="customer_phone" class="form-control" value="<?=htmlspecialchars($data['customer_phone']??'')?>" placeholder="08xxxxxxxxxx">
            </div>
          </div>

          <div class="grid grid-2" style="gap:12px;">
            <div class="form-group mb-10">
              <label class="form-label">Pilih Driver <span>*</span></label>
              <select name="driver_name" id="driver_select" class="form-control" required>
                <option value="">-- Pilih Supir --</option>
                <?php foreach($drivers as $d): ?>
                  <option value="<?= htmlspecialchars($d['name']) ?>" <?= ($data['driver_name'] ?? '') === $d['name'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <small id="driver-hint" style="color:var(--text-muted);font-size:11px;display:none;margin-top:4px;"></small>
            </div>
            <div class="form-group mb-10">
              <label class="form-label">Pilih Kendaraan <span>*</span></label>
              <select name="vehicle_number" id="vehicle_select" class="form-control text-mono" required>
                <option value="">-- Pilih Kendaraan --</option>
                <?php foreach($vehicles as $v): ?>
                  <option value="<?= htmlspecialchars($v['plate_number']) ?>" <?= ($data['vehicle_number'] ?? '') === $v['plate_number'] ? 'selected' : '' ?>><?= htmlspecialchars($v['plate_number']) ?> (<?= htmlspecialchars($v['vehicle_type']) ?>)</option>
                <?php endforeach; ?>
              </select>
              <small id="vehicle-hint" style="color:var(--text-muted);font-size:11px;display:none;margin-top:4px;"></small>
            </div>
          </div>

          <div class="form-group mb-0">
            <label class="form-label">Catatan / Alasan</label>
            <textarea name="notes" class="form-control" rows="2" placeholder="Contoh: Pengiriman sampel..."><?=htmlspecialchars($data['notes']??'')?></textarea>
          </div>
        </div>

      </div>

      <div style="display:flex;gap:10px;margin-top:16px;padding-top:16px;border-top:1px solid var(--border);">
        <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Simpan Data Manual</button>
        <a href="<?=APP_URL?>/admin-ab/modules/stock_out/index.php" class="btn btn-secondary">Batal</a>
      </div>
    </form>
  </div>
</div>
</div>
<?php include __DIR__.'/../../partials/footer.php'; ?>

<script>
const stockData     = <?= json_encode(array_column($materials, null, 'id')) ?>;
const allDrivers    = <?= json_encode($drivers) ?>;
const allVehicles   = <?= json_encode($vehicles) ?>;
const PT            = <?= json_encode(getPtCoords()) ?>;
const OPERATIONAL   = {
    avgSpeed:     <?= AVG_SPEED_KMH ?>,
    roadFactor:   <?= ROAD_FACTOR ?>,
    unloadBuffer: <?= UNLOAD_BUFFER_MIN ?>,
    washBuffer:   <?= WASH_BUFFER_MIN ?>
};

document.getElementById('mat-out').addEventListener('change', function() {
  const id = this.value;
  const info = document.getElementById('stock-info');
  if (id && stockData[id] !== undefined) {
    document.getElementById('stock-val').textContent = Number(stockData[id].current_stock).toLocaleString('id-ID') + ' ' + stockData[id].unit;
    info.style.display = 'block';
  } else { info.style.display = 'none'; }
});

function extractCoords(address) {
    if (!address) return null;
    const m = address.match(/maps\.google\.com\/\?q=(-?\d+\.\d+),(-?\d+\.\d+)/i);
    return m ? { lat: parseFloat(m[1]), lng: parseFloat(m[2]) } : null;
}
function haversineKm(lat1, lng1, lat2, lng2) {
    const R = 6371;
    const dLat = (lat2 - lat1) * Math.PI / 180;
    const dLng = (lng2 - lng1) * Math.PI / 180;
    const a = Math.sin(dLat/2)**2 + Math.cos(lat1*Math.PI/180) * Math.cos(lat2*Math.PI/180) * Math.sin(dLng/2)**2;
    return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
}
function addMinutes(dateStr, minutes) {
    const d = new Date(dateStr.replace(' ', 'T'));
    d.setMinutes(d.getMinutes() + minutes);
    return d;
}
function fmtHM(d) {
    return String(d.getHours()).padStart(2,'0') + ':' + String(d.getMinutes()).padStart(2,'0');
}

// === AJAX fetch daftar armada sibuk pada range tertentu ===
async function fetchBusyArmada(outDT, etrDT) {
    try {
        const params = new URLSearchParams({
            out_dt: outDT.toISOString().slice(0, 19).replace('T', ' '),
            etr_dt: etrDT.toISOString().slice(0, 19).replace('T', ' '),
        });
        const res = await fetch('<?=APP_URL?>/admin-ab/modules/orders/busy_armada.php?' + params.toString());
        if (!res.ok) return [];
        return await res.json();
    } catch (e) { return []; }
}

async function updatePreviewAndArmada() {
    const destination = document.getElementById('destination').value.trim();
    const tanggal     = document.getElementById('out_date').value;
    const jam         = document.getElementById('out_time').value;
    const override    = document.getElementById('override_unload').value;
    const preview     = document.getElementById('preview-content');

    const coords = extractCoords(destination);
    if (!coords || !tanggal || !jam) {
        preview.innerHTML = '<em>Klik peta + isi tanggal & jam untuk melihat perhitungan.</em>';
        renderDropdowns(allDrivers, allVehicles, new Set(), new Set());
        return;
    }

    const distanceKm = haversineKm(PT.lat, PT.lng, coords.lat, coords.lng) * OPERATIONAL.roadFactor;
    const travelMin  = (distanceKm / OPERATIONAL.avgSpeed) * 60;
    const unloadMin  = override !== '' ? parseInt(override) : OPERATIONAL.unloadBuffer;
    const durPP      = Math.round(2 * travelMin + unloadMin + OPERATIONAL.washBuffer);

    const etaTibaDT       = addMinutes(tanggal + ' ' + jam, travelMin);
    const selesaiBongkarDT= addMinutes(tanggal + ' ' + jam, travelMin + unloadMin);
    const etrDT           = addMinutes(tanggal + ' ' + jam, durPP);

    const h = Math.floor(durPP/60), m = durPP % 60;
    preview.innerHTML = `
        <div style="display:grid;grid-template-columns:1fr auto;gap:4px 16px;align-items:center;">
            <div><strong>Jarak PT → Tujuan:</strong></div><div>${distanceKm.toFixed(1)} km</div>
            <div><strong>Durasi PP:</strong></div><div>${h>0?h+' jam ':''}${m} menit</div>
            <div><strong>📤 Berangkat:</strong></div><div><span style="background:#e0e7ff;color:#3730a3;padding:2px 6px;border-radius:4px;font-weight:600;">${jam}</span></div>
            <div><strong>📍 ETA (tiba tujuan):</strong></div><div><span style="background:#dbeafe;color:#1e40af;padding:2px 6px;border-radius:4px;font-weight:600;">${fmtHM(etaTibaDT)}</span></div>
            <div><strong>🏗️ Selesai bongkar/cor:</strong></div><div><span style="background:#fef3c7;color:#92400e;padding:2px 6px;border-radius:4px;font-weight:600;">${fmtHM(selesaiBongkarDT)}</span></div>
            <div><strong>🏠 ETR (tiba PT):</strong></div><div><span style="background:#d1fae5;color:#065f46;padding:2px 6px;border-radius:4px;font-weight:600;">${fmtHM(etrDT)}</span></div>
        </div>
    `;

    const busyRows = await fetchBusyArmada(new Date(tanggal + 'T' + jam), etrDT);
    const busyDrivers  = new Set(busyRows.map(b => b.driver_name).filter(Boolean));
    const busyVehicles = new Set(busyRows.map(b => b.vehicle_number).filter(Boolean));

    renderDropdowns(allDrivers, allVehicles, busyDrivers, busyVehicles);
}

function renderDropdowns(drivers, vehicles, busyDrivers, busyVehicles) {
    const driverSel   = document.getElementById('driver_select');
    const vehicleSel  = document.getElementById('vehicle_select');
    const driverHint  = document.getElementById('driver-hint');
    const vehicleHint = document.getElementById('vehicle-hint');
    const prevDriver  = driverSel.value;
    const prevVehicle = vehicleSel.value;

    driverSel.innerHTML = '<option value="">-- Pilih Supir --</option>';
    let avail = 0;
    drivers.forEach(d => {
        const isBusy = busyDrivers.has(d.name);
        if (!isBusy) avail++;
        const opt = document.createElement('option');
        opt.value = d.name;
        opt.textContent = d.name + (isBusy ? ' (Operasi)' : '');
        opt.disabled = isBusy;
        if (d.name === prevDriver && !isBusy) opt.selected = true;
        driverSel.appendChild(opt);
    });
    if (avail === 0) {
        driverHint.style.display = 'block';
        driverHint.textContent = '⚠️ Tidak ada driver tersedia pada rentang waktu ini.';
        driverHint.style.color = '#dc2626';
    } else driverHint.style.display = 'none';

    vehicleSel.innerHTML = '<option value="">-- Pilih Kendaraan --</option>';
    avail = 0;
    vehicles.forEach(v => {
        const isBusy = busyVehicles.has(v.plate_number);
        if (!isBusy) avail++;
        const opt = document.createElement('option');
        opt.value = v.plate_number;
        opt.textContent = v.plate_number + ' (' + v.vehicle_type + ')' + (isBusy ? ' - Sibuk' : '');
        opt.disabled = isBusy;
        if (v.plate_number === prevVehicle && !isBusy) opt.selected = true;
        vehicleSel.appendChild(opt);
    });
    if (avail === 0) {
        vehicleHint.style.display = 'block';
        vehicleHint.textContent = '⚠️ Tidak ada kendaraan tersedia pada rentang waktu ini.';
        vehicleHint.style.color = '#dc2626';
    } else vehicleHint.style.display = 'none';

    if (prevDriver && busyDrivers.has(prevDriver)) {
        driverSel.value = '';
        driverHint.style.display = 'block';
        driverHint.textContent = 'Driver sebelumnya sedang sibuk — silakan pilih ulang.';
        driverHint.style.color = '#dc2626';
    }
    if (prevVehicle && busyVehicles.has(prevVehicle)) {
        vehicleSel.value = '';
        vehicleHint.style.display = 'block';
        vehicleHint.textContent = 'Kendaraan sebelumnya sedang sibuk — silakan pilih ulang.';
        vehicleHint.style.color = '#dc2626';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    const map = L.map('so-map').setView([<?= PT_LATITUDE ?>, <?= PT_LONGITUDE ?>], 11);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(map);
    let marker;

    const existingCoords = extractCoords(document.getElementById('destination').value);
    if (existingCoords) {
        marker = L.marker([existingCoords.lat, existingCoords.lng]).addTo(map);
        map.setView([existingCoords.lat, existingCoords.lng], 14);
    }

    map.on('click', function(e) {
        const lat = e.latlng.lat.toFixed(6);
        const lng = e.latlng.lng.toFixed(6);
        if (marker) marker.setLatLng(e.latlng);
        else marker = L.marker(e.latlng).addTo(map);

        const txt = document.getElementById('destination');
        const mapUrl = `https://maps.google.com/?q=${lat},${lng}`;
        let clean = txt.value.replace(/\n\n📍 Titik Lokasi Maps: https:\/\/maps\.google\.com\/\?q=[^\s]+/g, '').trim();
        txt.value = clean + (clean ? '\n\n' : '') + '📍 Titik Lokasi Maps: ' + mapUrl;

        updatePreviewAndArmada();
    });

    ['destination','out_date','out_time','override_unload'].forEach(id => {
        const el = document.getElementById(id);
        if (el) { el.addEventListener('input', updatePreviewAndArmada); el.addEventListener('change', updatePreviewAndArmada); }
    });

    updatePreviewAndArmada();

    document.getElementById('manual-stock-form').addEventListener('submit', function(e) {
        if (!extractCoords(document.getElementById('destination').value)) {
            e.preventDefault();
            alert('Klik peta untuk menandai lokasi tujuan terlebih dahulu.');
            return false;
        }
    });
});
</script>