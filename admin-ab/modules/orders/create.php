<?php
require_once __DIR__ . '/../../../config/database.php';
require_once __DIR__ . '/../../../config/app.php';
initSession(); requireLogin();

$pageTitle = 'Tambah Pesanan Baru';
$errors = [];
$user   = currentUser();

// Material aktif bertipe product
$materials = Database::fetchAll("SELECT id, name, unit, price, current_stock FROM materials WHERE type = 'product' AND is_active = true ORDER BY name");

// Driver & Kendaraan aktif
$drivers  = Database::fetchAll("SELECT name FROM drivers WHERE is_active = true ORDER BY name ASC");
$vehicles = Database::fetchAll("SELECT plate_number, vehicle_type FROM vehicles WHERE is_active = true ORDER BY plate_number ASC");

// Jadwal aktif untuk filter JS (fallback +2 jam untuk data lama tanpa estimated_return_time)
$activeSchedules = Database::fetchAll("
    SELECT so.id, so.order_id, so.driver_name, so.vehicle_number,
           COALESCE(so.delivery_date, so.out_date) AS delivery_date,
           COALESCE(so.out_time, o.delivery_time, '00:00') AS out_time,
           COALESCE(
               so.estimated_return_time,
               (COALESCE(so.delivery_date, so.out_date)
                + COALESCE(so.out_time, o.delivery_time, '00:00'::time)
                + INTERVAL '2 hours')
           ) AS estimated_return_time,
           COALESCE(o.status, 'manual') AS order_status,
           COALESCE(NULLIF(so.destination,''), NULLIF(o.delivery_address,''), '-') AS destination
    FROM stock_out so
    LEFT JOIN orders o ON so.order_id = o.id
    WHERE (o.status IS NULL OR o.status != 'rejected')
      AND NOT (so.order_id IS NOT NULL AND o.id IS NULL)
");

// State form
$data = [
    'customer_name'    => '',
    'customer_phone'   => '',
    'customer_email'   => '',
    'delivery_address' => '',
    'delivery_date'    => date('Y-m-d'),
    'delivery_time'    => date('H:i'),
    'override_unload'  => UNLOAD_BUFFER_MIN,
    'driver_name'      => '',
    'vehicle_number'   => '',
    'notes'            => '',
    'status'           => 'completed',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf()) {
        $errors[] = 'Token tidak valid.';
    } else {
        $data['customer_name']    = post('customer_name');
        $data['customer_phone']   = post('customer_phone');
        $data['customer_email']   = post('customer_email') ?: null;
        $data['delivery_address'] = post('delivery_address');
        $data['delivery_date']    = post('delivery_date') ?: date('Y-m-d');
        $data['delivery_time']    = post('delivery_time') ?: date('H:i');
        $data['override_unload']  = post('override_unload') !== '' ? max(1, min(180, postInt('override_unload'))) : UNLOAD_BUFFER_MIN;
        $data['driver_name']      = post('driver_name') ?: null;
        $data['vehicle_number']   = post('vehicle_number') ?: null;
        $data['notes']            = post('notes') ?: null;
        $data['status']           = post('status') ?: 'completed';

        $materialIds = $_POST['material_ids'] ?? [];
        $quantities  = $_POST['quantities'] ?? [];
        $prices      = $_POST['prices'] ?? [];

        // Validasi dasar
        if (empty($data['customer_name']))    $errors[] = 'Nama pelanggan wajib diisi.';
        if (empty($data['customer_phone']))   $errors[] = 'Nomor HP pelanggan wajib diisi.';
        if (empty($data['delivery_address'])) $errors[] = 'Alamat pengiriman wajib diisi.';
        if (empty($data['delivery_date']))    $errors[] = 'Tanggal pengiriman wajib diisi.';
        if (empty($materialIds))              $errors[] = 'Pilih minimal satu item material.';

        if (in_array($data['status'], ['completed', 'processing'])) {
            if (empty($data['driver_name']))    $errors[] = 'Pilih driver pengiriman.';
            if (empty($data['vehicle_number'])) $errors[] = 'Pilih kendaraan pengiriman.';
        }

        // Hitung jarak & durasi otomatis
        $coords       = extractCoordsFromAddress($data['delivery_address']);
        $previewCalc  = null;

        if (!$coords) {
            $errors[] = 'Lokasi proyek belum ditandai di peta. Klik peta untuk menandai titik pengiriman.';
        } else {
            $distanceKm  = calcDistanceKm($data['delivery_address']);
            $durationPP  = calcDurationPP($distanceKm, $data['override_unload']);
            $eta         = calcETA($data['delivery_date'], $data['delivery_time'], $distanceKm, $data['override_unload']);
            $etr         = calcETR($data['delivery_date'], $data['delivery_time'], $distanceKm, $data['override_unload']);

            $previewCalc = [
                'distance_km' => $distanceKm,
                'duration_pp' => $durationPP,
                'eta'         => $eta,
                'etr'         => $etr,
            ];

            // Cek bentrok armada
            if (in_array($data['status'], ['completed', 'processing'])) {
                $busy = getBusyArmadaForRange(
                    "{$data['delivery_date']} {$data['delivery_time']}:00",
                    $etr
                );
                $busyDrivers  = array_filter(array_column($busy, 'driver_name'));
                $busyVehicles = array_filter(array_column($busy, 'vehicle_number'));

                if ($data['driver_name'] && in_array($data['driver_name'], $busyDrivers, true)) {
                    $errors[] = "Driver '{$data['driver_name']}' sedang bertugas pada rentang waktu tersebut. Pilih driver lain.";
                }
                if ($data['vehicle_number'] && in_array($data['vehicle_number'], $busyVehicles, true)) {
                    $errors[] = "Kendaraan '{$data['vehicle_number']}' sedang bertugas pada rentang waktu tersebut. Pilih kendaraan lain.";
                }
            }
        }

        // Validasi item & stok
        $orderItems  = [];
        $totalAmount = 0;

        foreach ($materialIds as $idx => $mId) {
            $mId   = (int)$mId;
            $qty   = (int)($quantities[$idx] ?? 0);
            $price = (float)($prices[$idx] ?? 0);

            if ($mId > 0 && $qty > 0) {
                $mat = Database::fetchOne("SELECT name, current_stock FROM materials WHERE id = ?", [$mId]);
                if ($mat && $qty > $mat['current_stock']) {
                    $errors[] = "Stok {$mat['name']} tidak mencukupi. Tersedia: {$mat['current_stock']}";
                }
                $subtotal     = $qty * $price;
                $totalAmount += $subtotal;
                $orderItems[] = [
                    'material_id'    => $mId,
                    'quantity'       => $qty,
                    'price_per_unit' => $price,
                    'subtotal'       => $subtotal
                ];
            }
        }

        if (empty($orderItems) && empty($errors)) {
            $errors[] = 'Jumlah barang harus lebih dari 0.';
        }

        // Simpan
        if (empty($errors) && $previewCalc) {
            $orderNumber = 'ORD-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -4));

            $orderId = Database::insert('orders', [
                'order_number'          => $orderNumber,
                'customer_name'         => $data['customer_name'],
                'customer_phone'        => $data['customer_phone'],
                'customer_email'        => $data['customer_email'],
                'delivery_address'      => $data['delivery_address'],
                'delivery_date'         => $data['delivery_date'],
                'delivery_time'         => $data['delivery_time'],
                'notes'                 => $data['notes'],
                'status'                => $data['status'],
                'total_amount'          => $totalAmount,
                'processed_by'          => $user['id'],
                'processed_at'          => date('Y-m-d H:i:s'),
                'duration_pp'           => $previewCalc['duration_pp'],
                'estimated_finish_time' => $previewCalc['eta'],
                'estimated_return_time' => $previewCalc['etr'],
            ]);

            foreach ($orderItems as $item) {
                Database::insert('order_items', [
                    'order_id'       => $orderId,
                    'material_id'    => $item['material_id'],
                    'quantity'       => $item['quantity'],
                    'price_per_unit' => $item['price_per_unit'],
                    'subtotal'       => $item['subtotal']
                ]);

                if (in_array($data['status'], ['completed', 'processing'])) {
                    Database::query("UPDATE materials SET current_stock = current_stock - ? WHERE id = ?", [$item['quantity'], $item['material_id']]);

                    Database::insert('stock_out', [
                        'material_id'           => $item['material_id'],
                        'order_id'              => $orderId,
                        'quantity'              => $item['quantity'],
                        'destination'           => $data['delivery_address'],
                        'customer_name'         => $data['customer_name'],
                        'driver_name'           => $data['driver_name'],
                        'vehicle_number'        => $data['vehicle_number'],
                        'notes'                 => "Otomatis dari Pesanan Manual #{$orderNumber}",
                        'processed_by'          => $user['id'],
                        'out_date'              => $data['delivery_date'],
                        'out_time'              => $data['delivery_time'],
                        'delivery_date'         => $data['delivery_date'],
                        'duration_pp'           => $previewCalc['duration_pp'],
                        'estimated_finish_time' => $previewCalc['eta'],
                        'estimated_return_time' => $previewCalc['etr'],
                    ]);
                }
            }

            logActivity('create', 'orders', "Membuat pesanan manual: {$orderNumber}");
            setFlash('success', 'Pesanan berhasil dibuat. ETA & ETR dihitung otomatis.');
            redirect(APP_URL . '/admin-ab/modules/orders/view.php?id=' . $orderId);
        }
    }
}

include __DIR__ . '/../../partials/head.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<div class="admin-wrapper">
<?php include __DIR__ . '/../../partials/sidebar.php'; ?>
<div class="main-content">
<?php include __DIR__ . '/../../partials/topbar.php'; ?>
<div class="page-body">

<div class="mb-20">
  <a href="<?= APP_URL ?>/admin-ab/modules/orders/index.php" class="btn btn-ghost btn-sm" style="margin-bottom:8px;"><i class="fas fa-arrow-left"></i> Kembali</a>
  <h2 style="font-size:20px;font-weight:800;">Buat Pesanan Baru</h2>
</div>

<?php foreach ($errors as $e): ?>
  <div class="alert alert-danger"><i class="fas fa-exclamation-circle"></i> <?= htmlspecialchars($e) ?></div>
<?php endforeach; ?>

<form method="POST" id="form-order">
  <?= csrfField() ?>

  <!-- ====== CARD UTAMA ====== -->
  <div class="card mb-20">
    <div class="card-header"><div class="card-title">Informasi Pesanan</div></div>
    <div class="card-body">
      <div class="grid" style="grid-template-columns: 1fr 1fr; gap: 28px;">

        <!-- KIRI: INFO PELANGGAN -->
        <div>
          <h4 style="font-size:13px;font-weight:700;color:var(--brand-600);margin:0 0 14px 0;padding-bottom:8px;border-bottom:2px solid var(--brand-100);"><i class="fas fa-user"></i> Informasi Pelanggan</h4>

          <div class="form-group">
            <label class="form-label">Nama Pelanggan <span>*</span></label>
            <input type="text" name="customer_name" class="form-control" value="<?= htmlspecialchars($data['customer_name']) ?>" required placeholder="Contoh: Budi Santoso">
          </div>

          <div class="form-group">
            <label class="form-label">Nomor WhatsApp/HP <span>*</span></label>
            <input type="text" name="customer_phone" class="form-control" value="<?= htmlspecialchars($data['customer_phone']) ?>" required placeholder="08123456789">
          </div>

          <div class="form-group">
            <label class="form-label">Email (Opsional)</label>
            <input type="email" name="customer_email" class="form-control" value="<?= htmlspecialchars($data['customer_email'] ?? '') ?>" placeholder="pelanggan@email.com">
          </div>

          <div class="form-group">
            <label class="form-label">Catatan Pelanggan</label>
            <textarea name="notes" class="form-control" rows="3" placeholder="Catatan tambahan..."><?= htmlspecialchars($data['notes'] ?? '') ?></textarea>
          </div>

          <!-- ====== ITEM MATERIAL (VERTIKAL, DI KIRI BAWAH) ====== -->
          <div style="margin-top:20px;padding-top:16px;border-top:2px solid var(--brand-100);">
            <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">
              <h4 style="font-size:13px;font-weight:700;color:var(--brand-600);margin:0;"><i class="fas fa-boxes"></i> Item Material</h4>
              <button type="button" class="btn btn-sm btn-secondary" id="add-item-btn"><i class="fas fa-plus"></i> Tambah</button>
            </div>

            <div id="items-container"></div>

            <div style="padding:12px 14px;background:var(--bg-muted);border-radius:8px;text-align:right;margin-top:10px;">
              <span style="font-size:13px;color:var(--text-muted);">Grand Total: </span>
              <strong style="font-size:18px;color:var(--brand-600);" id="grand-total">Rp 0</strong>
            </div>
          </div>
        </div>

        <!-- KANAN: PENGIRIMAN + ARMADA -->
        <div>
          <h4 style="font-size:13px;font-weight:700;color:var(--brand-600);margin:0 0 14px 0;padding-bottom:8px;border-bottom:2px solid var(--brand-100);"><i class="fas fa-truck"></i> Pengiriman & Armada</h4>

          <div class="form-group">
            <label class="form-label">Alamat Pengiriman / Proyek <span>*</span></label>
            <textarea name="delivery_address" id="admin_delivery_address" class="form-control" rows="2" required placeholder="Alamat lengkap tujuan..."><?= htmlspecialchars($data['delivery_address']) ?></textarea>
          </div>

          <div class="form-group">
            <label class="form-label"><i class="fas fa-map-marker-alt" style="color:#ef4444;"></i> Klik Peta untuk Tandai Lokasi Proyek <span>*</span></label>
            <div id="admin-map" style="height:200px; border-radius:8px; border:1px solid var(--border);"></div>
            <small style="color:var(--text-muted);font-size:11.5px;display:block;margin-top:6px;">
              <i class="fas fa-info-circle"></i> Klik peta untuk menentukan titik. Jarak & durasi PP dihitung otomatis.
            </small>
          </div>

          <div class="grid grid-2">
            <div class="form-group">
              <label class="form-label">Tanggal Kirim <span>*</span></label>
              <input type="date" name="delivery_date" id="delivery_date" class="form-control" value="<?= htmlspecialchars($data['delivery_date']) ?>" required>
            </div>
            <div class="form-group">
              <label class="form-label">Jam Berangkat <span>*</span></label>
              <input type="time" name="delivery_time" id="delivery_time" class="form-control" value="<?= htmlspecialchars($data['delivery_time']) ?>" required>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Waktu Bongkar/Cor (menit)</label>
            <input type="number" name="override_unload" id="override_unload" class="form-control" value="<?= (int)$data['override_unload'] ?>" min="1" max="180">
            <small style="color:var(--text-muted);font-size:11.5px;display:block;margin-top:4px;">
              <i class="fas fa-info-circle"></i> Default <?= UNLOAD_BUFFER_MIN ?> menit. Naikkan kalau proyek susah akses.
            </small>
          </div>

          <!-- Preview perhitungan -->
          <div id="preview-box" style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:12px 14px;margin-bottom:16px;font-size:13px;">
            <div style="font-weight:700;color:#0369a1;margin-bottom:8px;"><i class="fas fa-calculator"></i> Preview Perhitungan</div>
            <div id="preview-content" style="color:var(--text-secondary);font-size:12.5px;">
              <em>Isi alamat + klik peta + isi tanggal & jam untuk melihat perhitungan.</em>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Status Pesanan</label>
            <select name="status" id="order_status" class="form-control">
              <option value="completed"  <?= $data['status'] === 'completed'  ? 'selected' : '' ?>>✅ Selesai (langsung potong stok)</option>
              <option value="processing" <?= $data['status'] === 'processing' ? 'selected' : '' ?>>🔄 Diproses</option>
              <option value="pending"    <?= $data['status'] === 'pending'    ? 'selected' : '' ?>>⏳ Menunggu (belum assign armada)</option>
            </select>
          </div>

          <div id="armada-section" style="padding:12px;background:var(--bg-muted);border-radius:8px;border:1px solid var(--border);">
            <div style="font-size:12px;color:var(--text-muted);margin-bottom:10px;">
              <i class="fas fa-info-circle"></i> Dropdown hanya menampilkan armada yang <strong>tersedia</strong> pada rentang waktu tersebut.
            </div>

            <div class="form-group mb-10">
              <label class="form-label" style="font-size:12px;">Pilih Driver <span>*</span></label>
              <select name="driver_name" id="driver_select" class="form-control">
                <option value="">-- Pilih Supir --</option>
                <?php foreach ($drivers as $d): ?>
                  <option value="<?= htmlspecialchars($d['name']) ?>" <?= ($data['driver_name'] ?? '') === $d['name'] ? 'selected' : '' ?>><?= htmlspecialchars($d['name']) ?></option>
                <?php endforeach; ?>
              </select>
              <small id="driver-hint" style="color:var(--text-muted);font-size:11px;display:none;margin-top:4px;"></small>
            </div>

            <div class="form-group mb-0">
              <label class="form-label" style="font-size:12px;">Pilih Kendaraan <span>*</span></label>
              <select name="vehicle_number" id="vehicle_select" class="form-control text-mono">
                <option value="">-- Pilih Kendaraan --</option>
                <?php foreach ($vehicles as $v): ?>
                  <option value="<?= htmlspecialchars($v['plate_number']) ?>" <?= ($data['vehicle_number'] ?? '') === $v['plate_number'] ? 'selected' : '' ?>><?= htmlspecialchars($v['plate_number']) ?> (<?= htmlspecialchars($v['vehicle_type']) ?>)</option>
                <?php endforeach; ?>
              </select>
              <small id="vehicle-hint" style="color:var(--text-muted);font-size:11px;display:none;margin-top:4px;"></small>
            </div>
          </div>
        </div>

      </div>
    </div>
  </div>



  <div style="display:flex;gap:10px;">
    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> Simpan Pesanan</button>
    <a href="<?= APP_URL ?>/admin-ab/modules/orders/index.php" class="btn btn-secondary">Batal</a>
  </div>
</form>

</div>
<?php include __DIR__ . '/../../partials/footer.php'; ?>

<script>
const materialsData = <?= json_encode($materials) ?>;
const allDrivers    = <?= json_encode($drivers) ?>;
const allVehicles   = <?= json_encode($vehicles) ?>;
const activeSchedules = <?= json_encode($activeSchedules, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

const PT = <?= json_encode(getPtCoords()) ?>;
const OPERATIONAL = {
    avgSpeed:    <?= AVG_SPEED_KMH ?>,
    roadFactor:  <?= ROAD_FACTOR ?>,
    unloadBuffer:<?= UNLOAD_BUFFER_MIN ?>,
    washBuffer:  <?= WASH_BUFFER_MIN ?>
};

function formatRupiah(n) { return 'Rp ' + Number(n).toLocaleString('id-ID'); }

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

function updatePreviewAndArmada() {
    const address  = document.getElementById('admin_delivery_address').value.trim();
    const tanggal  = document.getElementById('delivery_date').value;
    const jam      = document.getElementById('delivery_time').value;
    const override = document.getElementById('override_unload').value;
    const preview  = document.getElementById('preview-content');

    const coords = extractCoords(address);
    if (!coords || !tanggal || !jam) {
        preview.innerHTML = '<em>Isi alamat + klik peta + isi tanggal & jam untuk melihat perhitungan.</em>';
        renderDropdowns(allDrivers, allVehicles, new Set(), new Set());
        return;
    }

    const distanceKm = haversineKm(PT.lat, PT.lng, coords.lat, coords.lng) * OPERATIONAL.roadFactor;
    const travelMin  = (distanceKm / OPERATIONAL.avgSpeed) * 60;
    const unloadMin  = override !== '' ? parseInt(override) : OPERATIONAL.unloadBuffer;
    const durPP      = Math.round(2 * travelMin + unloadMin + OPERATIONAL.washBuffer);

    const outDT           = new Date(tanggal + 'T' + jam);
    const etaTibaDT       = addMinutes(tanggal + ' ' + jam, travelMin);
    const selesaiBongkarDT = addMinutes(tanggal + ' ' + jam, travelMin + unloadMin);
    const etrDT           = addMinutes(tanggal + ' ' + jam, durPP);

    const h = Math.floor(durPP / 60), m = durPP % 60;
    preview.innerHTML = `
        <div style="display:grid;grid-template-columns:1fr auto;gap:4px 16px;align-items:center;">
            <div><strong>Jarak PT → Proyek:</strong></div><div>${distanceKm.toFixed(1)} km</div>
            <div><strong>Durasi PP:</strong></div><div>${h > 0 ? h + ' jam ' : ''}${m} menit</div>
            <div><strong>📤 Berangkat:</strong></div><div><span style="background:#e0e7ff;color:#3730a3;padding:2px 6px;border-radius:4px;font-weight:600;">${jam}</span></div>
            <div><strong>📍 ETA (tiba proyek):</strong></div><div><span style="background:#dbeafe;color:#1e40af;padding:2px 6px;border-radius:4px;font-weight:600;">${fmtHM(etaTibaDT)}</span></div>
            <div><strong>🏗️ Selesai bongkar/cor:</strong></div><div><span style="background:#fef3c7;color:#92400e;padding:2px 6px;border-radius:4px;font-weight:600;">${fmtHM(selesaiBongkarDT)}</span></div>
            <div><strong>🏠 ETR (tiba PT):</strong></div><div><span style="background:#d1fae5;color:#065f46;padding:2px 6px;border-radius:4px;font-weight:600;">${fmtHM(etrDT)}</span></div>
        </div>
    `;

    const busy = activeSchedules.filter(s => {
        const sOut = new Date(s.delivery_date + 'T' + s.out_time);
        const sRet = new Date(s.estimated_return_time.replace(' ', 'T'));
        return sOut < etrDT && sRet > outDT;
    });

    const busyDrivers  = new Set(busy.map(b => b.driver_name).filter(Boolean));
    const busyVehicles = new Set(busy.map(b => b.vehicle_number).filter(Boolean));

    renderDropdowns(allDrivers, allVehicles, busyDrivers, busyVehicles);
}

function renderDropdowns(drivers, vehicles, busyDrivers, busyVehicles) {
    const driverSel  = document.getElementById('driver_select');
    const vehicleSel = document.getElementById('vehicle_select');
    const driverHint = document.getElementById('driver-hint');
    const vehicleHint= document.getElementById('vehicle-hint');

    const prevDriver  = driverSel.value;
    const prevVehicle = vehicleSel.value;

    driverSel.innerHTML = '<option value="">-- Pilih Supir --</option>';
    let availDrivers = 0;
    drivers.forEach(d => {
        const isBusy = busyDrivers.has(d.name);
        if (!isBusy) availDrivers++;
        const opt = document.createElement('option');
        opt.value = d.name;
        opt.textContent = d.name + (isBusy ? ' (Operasi)' : '');
        opt.disabled = isBusy;
        if (d.name === prevDriver && !isBusy) opt.selected = true;
        driverSel.appendChild(opt);
    });

    if (availDrivers === 0) {
        driverHint.style.display = 'block';
        driverHint.textContent = '⚠️ Tidak ada driver tersedia pada rentang waktu ini.';
        driverHint.style.color = '#dc2626';
    } else {
        driverHint.style.display = 'none';
    }

    vehicleSel.innerHTML = '<option value="">-- Pilih Kendaraan --</option>';
    let availVehicles = 0;
    vehicles.forEach(v => {
        const isBusy = busyVehicles.has(v.plate_number);
        if (!isBusy) availVehicles++;
        const opt = document.createElement('option');
        opt.value = v.plate_number;
        opt.textContent = v.plate_number + ' (' + v.vehicle_type + ')' + (isBusy ? ' - Sibuk' : '');
        opt.disabled = isBusy;
        if (v.plate_number === prevVehicle && !isBusy) opt.selected = true;
        vehicleSel.appendChild(opt);
    });

    if (availVehicles === 0) {
        vehicleHint.style.display = 'block';
        vehicleHint.textContent = '⚠️ Tidak ada kendaraan tersedia pada rentang waktu ini.';
        vehicleHint.style.color = '#dc2626';
    } else {
        vehicleHint.style.display = 'none';
    }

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
function createRow() {
    const div = document.createElement('div');
    div.className = 'item-card';
    div.style.cssText = 'background:#fff;border:1px solid var(--border);border-radius:8px;padding:12px;margin-bottom:10px;position:relative;';

    let opts = '<option value="">-- Pilih Material --</option>';
    materialsData.forEach(m => {
        opts += `<option value="${m.id}" data-price="${m.price}" data-stock="${m.current_stock}" data-unit="${m.unit}">${m.name} (Stok: ${m.current_stock} ${m.unit})</option>`;
    });

    div.innerHTML = `
        <button type="button" class="remove-row" style="position:absolute;top:8px;right:8px;background:#fee2e2;color:#dc2626;border:none;border-radius:4px;padding:3px 7px;cursor:pointer;font-size:11px;" title="Hapus item">
            <i class="fas fa-trash"></i>
        </button>
        <div style="margin-bottom:8px;">
            <label style="font-size:11px;color:var(--text-muted);display:block;margin-bottom:4px;">Material</label>
            <select name="material_ids[]" class="form-control mat-select" required style="font-size:13px;">${opts}</select>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px;">
            <div>
                <label style="font-size:11px;color:var(--text-muted);display:block;margin-bottom:4px;">Jumlah</label>
                <input type="number" name="quantities[]" class="form-control mat-qty" min="1" value="1" required style="font-size:13px;">
            </div>
            <div>
                <label style="font-size:11px;color:var(--text-muted);display:block;margin-bottom:4px;">Harga Satuan</label>
                <input type="number" name="prices[]" class="form-control mat-price" min="0" value="0" required style="font-size:13px;">
            </div>
        </div>
        <div style="text-align:right;font-size:12px;padding-top:6px;border-top:1px dashed var(--border);">
            Subtotal: <strong class="mat-subtotal" style="color:var(--brand-600);">Rp 0</strong>
        </div>
    `;
    document.getElementById('items-container').appendChild(div);

    const select   = div.querySelector('.mat-select');
    const qtyInput = div.querySelector('.mat-qty');
    const priceIn  = div.querySelector('.mat-price');

    select.addEventListener('change', function () {
        const opt = this.options[this.selectedIndex];
        priceIn.value = opt.value ? (opt.getAttribute('data-price') || 0) : 0;
        calculateTotals();
    });
    qtyInput.addEventListener('input', calculateTotals);
    priceIn.addEventListener('input', calculateTotals);
    div.querySelector('.remove-row').addEventListener('click', () => { div.remove(); calculateTotals(); });
}

function calculateTotals() {
    let total = 0;
    document.querySelectorAll('#items-container .item-card').forEach(card => {
        const q = parseFloat(card.querySelector('.mat-qty').value) || 0;
        const p = parseFloat(card.querySelector('.mat-price').value) || 0;
        const s = q * p;
        card.querySelector('.mat-subtotal').textContent = formatRupiah(s);
        total += s;
    });
    document.getElementById('grand-total').textContent = formatRupiah(total);
}

document.addEventListener('DOMContentLoaded', function () {
    const map = L.map('admin-map').setView([<?= PT_LATITUDE ?>, <?= PT_LONGITUDE ?>], 11);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19 }).addTo(map);
    let marker;

    const existingCoords = extractCoords(document.getElementById('admin_delivery_address').value);
    if (existingCoords) {
        marker = L.marker([existingCoords.lat, existingCoords.lng]).addTo(map);
        map.setView([existingCoords.lat, existingCoords.lng], 14);
    }

    map.on('click', function (e) {
        const lat = e.latlng.lat.toFixed(6);
        const lng = e.latlng.lng.toFixed(6);
        if (marker) marker.setLatLng(e.latlng);
        else marker = L.marker(e.latlng).addTo(map);

        const txt = document.getElementById('admin_delivery_address');
        const mapUrl = `https://maps.google.com/?q=${lat},${lng}`;
        let clean = txt.value.replace(/\n\n📍 Titik Lokasi Maps: https:\/\/maps\.google\.com\/\?q=[^\s]+/g, '').trim();
        txt.value = clean + (clean ? '\n\n' : '') + '📍 Titik Lokasi Maps: ' + mapUrl;

        updatePreviewAndArmada();
    });

    document.getElementById('add-item-btn').addEventListener('click', createRow);
    createRow();

    ['admin_delivery_address', 'delivery_date', 'delivery_time', 'override_unload'].forEach(id => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('input', updatePreviewAndArmada);
        if (el) el.addEventListener('change', updatePreviewAndArmada);
    });

    updatePreviewAndArmada();

    document.getElementById('form-order').addEventListener('submit', function (e) {
        const status = document.getElementById('order_status').value;
        if (['completed', 'processing'].includes(status)) {
            if (!document.getElementById('driver_select').value) {
                e.preventDefault();
                alert('Pilih driver terlebih dahulu (status ' + status + ' memerlukan armada).');
                return false;
            }
            if (!document.getElementById('vehicle_select').value) {
                e.preventDefault();
                alert('Pilih kendaraan terlebih dahulu.');
                return false;
            }
        }
    });
});
</script>