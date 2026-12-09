<?php 

  
//   / FILTER VALUES
$filterItem = $_GET['item'] ?? '';
$filterBrand = $_GET['brand'] ?? '';
$filterStatus = $_GET['status'] ?? '';
$filterType = $_GET['type'] ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';            
$filterCondition = $_GET['condition'] ?? '';
$filterLocation = $_GET['location'] ?? '';   // desktop_area_tb (asset_ledger.php)

// ASSET LEDGER: status / location / archive (admin/inventory/includes/asset_ledger.php)
require_once __DIR__ . '/asset_ledger.php';
$assetOn = asset_ready($conn);

/*
 * ----------------------------------------------------------------------------
 *  TAB: Equipment | Consumables  (GET kind)
 * ----------------------------------------------------------------------------
 *  ANO ITO : Hiwalay ang hindi nauubos (Equipment: asset / bulk) at ang
 *            nauubos (Consumables). Batay sa Tracking mode ng item type
 *            (Audit & Check > Item types; asset_tracking_sql()).
 *  DATA    : kind = equipment | consumables | all
 *            Walang kind sa Assets page -> equipment; ?view_item=ID -> ang tab
 *            ng item na iyon; status=consumable -> consumables.
 *            Ibang page na nag-i-include nito (hal. Dashboard) -> all.
 *  OUTPUT  : $filterKind, $kindSql (dagdag na AND), $kindTypeSql (sa item_type t)
 * ----------------------------------------------------------------------------
 */
$filterKind = is_string($_GET['kind'] ?? null) ? $_GET['kind'] : '';
if (!in_array($filterKind, ['equipment', 'consumables', 'all'], true)) {
    $filterKind = '';
    if (($_GET['page'] ?? '') !== 'inventory/all_assets') $filterKind = 'all';
    elseif ($filterStatus === 'consumable' || $filterStatus === 'consumed') $filterKind = 'consumables';
    elseif (ctype_digit((string) ($_GET['view_item'] ?? ''))) {
        $kvId = (int) $_GET['view_item'];
        $kv = $conn->query('SELECT ' . ($assetOn ? asset_tracking_sql() : "IF(i.type_id = 8, 'consumable', 'asset')")
                         . " FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id WHERE i.item_id = $kvId");
        $filterKind = ($kv && ($kv->fetch_row()[0] ?? '') === 'consumable') ? 'consumables' : 'equipment';
    } else $filterKind = 'equipment';
}
$kindTrackSql = $assetOn ? asset_tracking_sql() : "IF(i.type_id = 8, 'consumable', 'asset')";
$kindSql = $filterKind === 'consumables' ? " AND $kindTrackSql = 'consumable'"
         : ($filterKind === 'equipment' ? " AND $kindTrackSql <> 'consumable'" : '');
// item_type lang (t): pareho ng asset_tracking_sql() pero walang i
$kindTypeSql = $assetOn ? "COALESCE(t.tracking_mode, IF(t.type_id = 8, 'consumable', 'asset'))" : "IF(t.type_id = 8, 'consumable', 'asset')";
$kindTypeWhere = $filterKind === 'consumables' ? " WHERE $kindTypeSql = 'consumable'"
               : ($filterKind === 'equipment' ? " WHERE $kindTypeSql <> 'consumable'" : '');

// Fetch items
$itemsArr = [];
$itemQuery = $conn->query("SELECT DISTINCT i.name FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id WHERE 1=1" . $kindSql . " ORDER BY i.name ASC");
while($i = $itemQuery->fetch_assoc()){
    $itemsArr[] = $i['name'];
}

// Fetch brands
$brandsArr = [];
$brandQuery = $conn->query("SELECT DISTINCT i.brand FROM item_tb i LEFT JOIN item_type t ON t.type_id = i.type_id WHERE 1=1" . $kindSql . " ORDER BY i.brand ASC");
while($b = $brandQuery->fetch_assoc()){
    $brandsArr[] = $b['brand'];
}

// Fetch types
$typesArr = [];
$typeQuery = $conn->query("SELECT t.type_id, t.type_name FROM item_type t" . $kindTypeWhere . " ORDER BY t.type_name ASC");
while($t = $typeQuery->fetch_assoc()){
    $typesArr[] = $t;
}

// Iisang SELECT para sa page at sa AJAX save (inventory_row.php)
require_once __DIR__ . '/inventory_row.php';
$sql = inventory_base_sql();

$params = [];
$types = "";
$sql .= $kindSql;   // tab: Equipment | Consumables

if($filterItem){
    $sql .= " AND i.name = ?";
    $params[] = $filterItem;
    $types .= "s";
}

if($filterBrand){
    $sql .= " AND i.brand = ?";
    $params[] = $filterBrand;
    $types .= "s";
}

if($filterType){
    $sql .= " AND i.type_id = ?";
    $params[] = $filterType;
    $types .= "i";
}

// Archive: nakatago maliban kung "Archived" ang pinili
if ($assetOn && $filterStatus !== 'archived') {
    $sql .= " AND IFNULL(i.is_archived, 0) = 0";
}
if ($assetOn && $filterLocation !== '') {
    $sql .= " AND i.location_id = ?";
    $params[] = (int) $filterLocation;
    $types .= "i";
}

if ($assetOn && $filterStatus) {
    // Bagong status (iisang tuntunin: asset_state_sql)
    //   use       = Deployed + Borrowed + Installed (dating "In use")
    //   attention = In Repair + Missing + No record (kailangang asikasuhin)
    $stateSql = asset_state_sql();
    if ($filterStatus === 'low') {
        $lowT = (int) ($conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'low_stock_threshold'")->fetch_row()[0] ?? 5);
        $sql .= " AND i.quantity > 0 AND i.quantity <= " . $lowT;
    } elseif ($filterStatus === 'use') {
        $sql .= " AND $stateSql IN ('deployed', 'borrowed', 'installed')";
    } elseif ($filterStatus === 'consumable') {
        $sql .= " AND " . asset_tracking_sql() . " = 'consumable'";
    } elseif ($filterStatus === 'attention') {
        $sql .= " AND $stateSql IN ('repair', 'missing', 'unknown')";
    } elseif (isset(asset_states()[$filterStatus])) {
        $sql .= " AND $stateSql = ?";
        $params[] = $filterStatus;
        $types .= "s";
    }
} elseif($filterStatus){
    if($filterStatus == "stock"){
        $sql .= " AND i.quantity > 0";
    }
    elseif($filterStatus == "use"){
        $sql .= " AND i.quantity = 0 AND i.type_id != 8";
    }
    elseif($filterStatus == "consumed"){
        $sql .= " AND i.type_id = 8";
    }
    elseif($filterStatus == "low"){
        // Low stock: may laman pero hanggang sa threshold (Settings > Inventory: Low stock threshold)
        $lowT = (int) ($conn->query("SELECT setting_value FROM system_settings WHERE setting_key = 'low_stock_threshold'")->fetch_row()[0] ?? 5);
        $sql .= " AND i.quantity > 0 AND i.quantity <= " . $lowT;
    }
}
if($filterCondition){
    $sql .= " AND i.condition_id = ?";
    $params[] = $filterCondition;
    $types .= "i";
}
if($dateFrom && $dateTo){
    $sql .= " AND i.date_received BETWEEN ? AND ?";
    $params[] = $dateFrom;
    $params[] = $dateTo;
    $types .= "ss";
}

$sql .= " ORDER BY i.date_received DESC";
$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("SQL Error: " . $conn->error);
}

if (!empty($params)) {
    $stmt->bind_param($types, ...$params);
}

$stmt->execute(); // ✅ REQUIRED

$result = $stmt->get_result(); // ✅ NOW VALID

  
  // Fetch item types ORDER BY i.date_received DESC 
  $typeResult = $conn->query("SELECT type_id, type_name, description FROM item_type ORDER BY type_name ASC");
  
  // Fetch item names for filter
  $itemNames = $conn->query("SELECT DISTINCT name FROM item_tb ORDER BY name ASC");

    // Fetch data for charts
  // 1. Asset count by category with available and issued counts
  $catQuery = "
      SELECT 
          t.type_name,
          COUNT(*) as total,
          SUM(CASE WHEN i.quantity > 0 THEN 1 ELSE 0 END) as available,
          SUM(CASE WHEN i.quantity = 0 THEN 1 ELSE 0 END) as issued
      FROM item_tb i
      LEFT JOIN item_type t ON i.type_id = t.type_id
      GROUP BY t.type_name
      ORDER BY total DESC
  ";
  $catResult = $conn->query($catQuery);

  // 2. Asset status counts
  $statusQuery = "
      SELECT 
          SUM(CASE WHEN quantity > 0 THEN 1 ELSE 0 END) as available,
          SUM(CASE WHEN quantity = 0 THEN 1 ELSE 0 END) as out_of_stock
      FROM item_tb
  ";
  $statusResult = $conn->query($statusQuery);
  $statusRow = $statusResult->fetch_assoc();
  $available = $statusRow['available'] ?? 0;
  $outOfStock = $statusRow['out_of_stock'] ?? 0;

  // 3. Monthly asset additions (last 6 months)
  $monthQuery = "
      SELECT 
          DATE_FORMAT(date_received, '%b %Y') as month,
          COUNT(*) as count
      FROM item_tb 
      WHERE date_received >= DATE_SUB(NOW(), INTERVAL 6 MONTH)
      GROUP BY DATE_FORMAT(date_received, '%Y-%m')
      ORDER BY date_received
  ";
  $monthResult = $conn->query($monthQuery);

  // --- NEW: Query for available stock per item (excluding zero stock & duplicates) ---
  $stockPerItemSql = "
      SELECT 
          name, 
          SUM(quantity) AS total_quantity,
          type_id
      FROM item_tb 
      WHERE quantity > 0 
        AND type_id != 5
      GROUP BY name
      ORDER BY total_quantity DESC
  ";
  $stockPerItemResult = $conn->query($stockPerItemSql);

  // Prepare data for the new chart
  $itemLabels = [];
  $itemStocks = [];
  $itemType = [];
  if ($stockPerItemResult) {
      while ($row = $stockPerItemResult->fetch_assoc()) {
          $itemLabels[] = $row['name'];
          $itemStocks[] = (int)$row['total_quantity']; // Use aggregated total
          $itemType[] = (int)$row['type_id'];
      }
  }
?>
 
