<?php
// Enable strict error reporting
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// DB Connection Settings
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'blood_bank_db');

try {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    $conn->set_charset("utf8mb4");
} catch (Exception $e) {
    if (isset($_GET['api'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Database connection failed: ' . $e->getMessage()]);
        exit;
    } else {
        die("Database connection failed. Please ensure MySQL is running. Error: " . htmlspecialchars($e->getMessage()));
    }
}

// Session configuration
session_name('JAVAGOAT_BMS_SESSION');
session_start();

// Logout logic
if (isset($_GET['logout'])) {
    session_unset();
    session_destroy();
    header("Location: index.php");
    exit;
}

// Utility to send JSON response
function send_json($data, $status_code = 200) {
    header('Content-Type: application/json');
    http_response_code($status_code);
    echo json_encode($data);
    exit;
}

// Handle Login Submission
$login_error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');

    if (empty($username) || empty($password)) {
        $login_error = "Please fill in all fields.";
    } else {
        $stmt = $conn->prepare("SELECT id, username, password, name, role FROM users WHERE username = ?");
        $stmt->bind_param("s", $username);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($user = $result->fetch_assoc()) {
            if (password_verify($password, $user['password'])) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['name'] = $user['name'];
                $_SESSION['role'] = $user['role'];
                
                header("Location: index.php");
                exit;
            }
        }
        $login_error = "Invalid username or password.";
    }
}

// API Endpoints Router (Requires authenticated session)
if (isset($_GET['api'])) {
    if (!isset($_SESSION['user_id'])) {
        send_json(['success' => false, 'message' => 'Unauthorized. Please log in.'], 401);
    }

    $action = $_GET['api'];

    try {
        switch ($action) {
            case 'stats':
                // Dashboard Card Counts
                $total_donors = $conn->query("SELECT COUNT(*) FROM donors")->fetch_row()[0];
                $total_patients = $conn->query("SELECT COUNT(*) FROM patients")->fetch_row()[0];
                $total_units = $conn->query("SELECT IFNULL(SUM(units_available), 0) FROM blood_inventory")->fetch_row()[0];
                $pending_requests = $conn->query("SELECT COUNT(*) FROM blood_requests WHERE status = 'Pending'")->fetch_row()[0];
                $donations_30days = $conn->query("SELECT COUNT(*) FROM donations WHERE donated_at >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetch_row()[0];
                $critical_stock = $conn->query("SELECT COUNT(*) FROM blood_inventory WHERE units_available < 5.00")->fetch_row()[0];

                // Blood Inventory data
                $inv_res = $conn->query("SELECT blood_type, units_available, updated_at FROM blood_inventory ORDER BY blood_type ASC");
                $inventory = $inv_res->fetch_all(MYSQLI_ASSOC);

                // 6-month Donations vs Requests Chart Dataset
                $months = [];
                for ($i = 5; $i >= 0; $i--) {
                    $months[date('Y-m', strtotime("-$i months"))] = [
                        'label' => date('M Y', strtotime("-$i months")),
                        'donations' => 0.0,
                        'requests' => 0.0
                    ];
                }

                $don_res = $conn->query("SELECT DATE_FORMAT(donated_at, '%Y-%m') as m, SUM(units) as total FROM donations GROUP BY m");
                while ($row = $don_res->fetch_assoc()) {
                    if (isset($months[$row['m']])) {
                        $months[$row['m']]['donations'] = (float)$row['total'];
                    }
                }

                $req_res = $conn->query("SELECT DATE_FORMAT(created_at, '%Y-%m') as m, SUM(units_required) as total FROM blood_requests GROUP BY m");
                while ($row = $req_res->fetch_assoc()) {
                    if (isset($months[$row['m']])) {
                        $months[$row['m']]['requests'] = (float)$row['total'];
                    }
                }

                $labels = [];
                $donations_chart = [];
                $requests_chart = [];
                foreach ($months as $m => $data) {
                    $labels[] = $data['label'];
                    $donations_chart[] = $data['donations'];
                    $requests_chart[] = $data['requests'];
                }

                // Blood type distribution (from donations history)
                $dist_res = $conn->query("SELECT blood_type, IFNULL(SUM(units), 0) as total FROM donations GROUP BY blood_type");
                $distribution = [];
                while ($row = $dist_res->fetch_assoc()) {
                    $distribution[$row['blood_type']] = (float)$row['total'];
                }
                foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $bt) {
                    if (!isset($distribution[$bt])) {
                        $distribution[$bt] = 0.0;
                    }
                }

                send_json([
                    'success' => true,
                    'totals' => [
                        'donors' => (int)$total_donors,
                        'patients' => (int)$total_patients,
                        'units' => (float)$total_units,
                        'pending_requests' => (int)$pending_requests,
                        'donations_30days' => (int)$donations_30days,
                        'critical_stock' => (int)$critical_stock
                    ],
                    'inventory' => $inventory,
                    'charts' => [
                        'labels' => $labels,
                        'donations' => $donations_chart,
                        'requests' => $requests_chart,
                        'distribution' => array_values($distribution),
                        'distribution_labels' => array_keys($distribution)
                    ]
                ]);
                break;

            case 'get_donors':
                $search = trim($_GET['search'] ?? '');
                if ($search !== '') {
                    $stmt = $conn->prepare("SELECT * FROM donors WHERE name LIKE ? OR blood_type LIKE ? ORDER BY name ASC");
                    $like_search = "%$search%";
                    $stmt->bind_param("ss", $like_search, $like_search);
                } else {
                    $stmt = $conn->prepare("SELECT * FROM donors ORDER BY name ASC");
                }
                $stmt->execute();
                send_json(['success' => true, 'donors' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
                break;

            case 'add_donor':
                $name = trim($_POST['name'] ?? '');
                $age = intval($_POST['age'] ?? 0);
                $blood_type = trim($_POST['blood_type'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $address = trim($_POST['address'] ?? '');
                $gender = trim($_POST['gender'] ?? '');
                $last_donation = trim($_POST['last_donation'] ?? '');
                if ($last_donation === '') $last_donation = null;

                if (empty($name) || $age <= 0 || empty($blood_type) || empty($phone) || empty($email) || empty($address) || empty($gender)) {
                    send_json(['success' => false, 'message' => 'Please fill in all required fields.'], 400);
                }

                $stmt = $conn->prepare("INSERT INTO donors (name, age, blood_type, phone, email, address, gender, last_donation) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("sissssss", $name, $age, $blood_type, $phone, $email, $address, $gender, $last_donation);
                $stmt->execute();
                send_json(['success' => true, 'message' => 'Donor registered successfully.']);
                break;

            case 'update_donor':
                $id = intval($_POST['id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $age = intval($_POST['age'] ?? 0);
                $blood_type = trim($_POST['blood_type'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $email = trim($_POST['email'] ?? '');
                $address = trim($_POST['address'] ?? '');
                $gender = trim($_POST['gender'] ?? '');
                $last_donation = trim($_POST['last_donation'] ?? '');
                if ($last_donation === '') $last_donation = null;

                if ($id <= 0 || empty($name) || $age <= 0 || empty($blood_type) || empty($phone) || empty($email) || empty($address) || empty($gender)) {
                    send_json(['success' => false, 'message' => 'Please fill in all required fields.'], 400);
                }

                $stmt = $conn->prepare("UPDATE donors SET name=?, age=?, blood_type=?, phone=?, email=?, address=?, gender=?, last_donation=? WHERE id=?");
                $stmt->bind_param("sissssssi", $name, $age, $blood_type, $phone, $email, $address, $gender, $last_donation, $id);
                $stmt->execute();
                send_json(['success' => true, 'message' => 'Donor updated successfully.']);
                break;

            case 'delete_donor':
                $id = intval($_POST['id'] ?? 0);
                if ($id <= 0) {
                    send_json(['success' => false, 'message' => 'Invalid Donor ID.'], 400);
                }
                $stmt = $conn->prepare("DELETE FROM donors WHERE id = ?");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                send_json(['success' => true, 'message' => 'Donor deleted successfully.']);
                break;

            case 'get_patients':
                $search = trim($_GET['search'] ?? '');
                if ($search !== '') {
                    $stmt = $conn->prepare("SELECT * FROM patients WHERE name LIKE ? ORDER BY name ASC");
                    $like_search = "%$search%";
                    $stmt->bind_param("s", $like_search);
                } else {
                    $stmt = $conn->prepare("SELECT * FROM patients ORDER BY name ASC");
                }
                $stmt->execute();
                send_json(['success' => true, 'patients' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
                break;

            case 'add_patient':
                $name = trim($_POST['name'] ?? '');
                $age = intval($_POST['age'] ?? 0);
                $blood_type = trim($_POST['blood_type'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $disease = trim($_POST['disease'] ?? '');
                $gender = trim($_POST['gender'] ?? '');
                $address = trim($_POST['address'] ?? '');

                if (empty($name) || $age <= 0 || empty($blood_type) || empty($phone) || empty($disease) || empty($gender) || empty($address)) {
                    send_json(['success' => false, 'message' => 'Please fill in all required fields.'], 400);
                }

                $stmt = $conn->prepare("INSERT INTO patients (name, age, blood_type, phone, disease, gender, address) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("sisssss", $name, $age, $blood_type, $phone, $disease, $gender, $address);
                $stmt->execute();
                send_json(['success' => true, 'message' => 'Patient registered successfully.']);
                break;

            case 'update_patient':
                $id = intval($_POST['id'] ?? 0);
                $name = trim($_POST['name'] ?? '');
                $age = intval($_POST['age'] ?? 0);
                $blood_type = trim($_POST['blood_type'] ?? '');
                $phone = trim($_POST['phone'] ?? '');
                $disease = trim($_POST['disease'] ?? '');
                $gender = trim($_POST['gender'] ?? '');
                $address = trim($_POST['address'] ?? '');

                if ($id <= 0 || empty($name) || $age <= 0 || empty($blood_type) || empty($phone) || empty($disease) || empty($gender) || empty($address)) {
                    send_json(['success' => false, 'message' => 'Please fill in all required fields.'], 400);
                }

                $stmt = $conn->prepare("UPDATE patients SET name=?, age=?, blood_type=?, phone=?, disease=?, gender=?, address=? WHERE id=?");
                $stmt->bind_param("sisssssi", $name, $age, $blood_type, $phone, $disease, $gender, $address, $id);
                $stmt->execute();
                send_json(['success' => true, 'message' => 'Patient updated successfully.']);
                break;

            case 'delete_patient':
                $id = intval($_POST['id'] ?? 0);
                if ($id <= 0) {
                    send_json(['success' => false, 'message' => 'Invalid Patient ID.'], 400);
                }
                $stmt = $conn->prepare("DELETE FROM patients WHERE id = ?");
                $stmt->bind_param("i", $id);
                $stmt->execute();
                send_json(['success' => true, 'message' => 'Patient deleted successfully.']);
                break;

            case 'get_donations':
                $stmt = $conn->prepare("SELECT d.*, dr.name as donor_name FROM donations d JOIN donors dr ON d.donor_id = dr.id ORDER BY d.donated_at DESC, d.id DESC");
                $stmt->execute();
                send_json(['success' => true, 'donations' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
                break;

            case 'add_donation':
                $donor_id = intval($_POST['donor_id'] ?? 0);
                $blood_type = trim($_POST['blood_type'] ?? '');
                $units = floatval($_POST['units'] ?? 0.0);
                $donated_at = trim($_POST['donated_at'] ?? '');
                $notes = trim($_POST['notes'] ?? '');

                if ($donor_id <= 0 || empty($blood_type) || $units <= 0 || empty($donated_at)) {
                    send_json(['success' => false, 'message' => 'Please fill in all required fields.'], 400);
                }

                $conn->begin_transaction();
                try {
                    // Record Donation
                    $stmt = $conn->prepare("INSERT INTO donations (donor_id, blood_type, units, donated_at, notes) VALUES (?, ?, ?, ?, ?)");
                    $stmt->bind_param("isdss", $donor_id, $blood_type, $units, $donated_at, $notes);
                    $stmt->execute();

                    // Update Donor Last Donation Date
                    $stmt2 = $conn->prepare("UPDATE donors SET last_donation = ? WHERE id = ?");
                    $stmt2->bind_param("si", $donated_at, $donor_id);
                    $stmt2->execute();

                    // Add to Inventory
                    $stmt3 = $conn->prepare("INSERT INTO blood_inventory (blood_type, units_available) VALUES (?, ?) ON DUPLICATE KEY UPDATE units_available = units_available + ?");
                    $stmt3->bind_param("sdd", $blood_type, $units, $units);
                    $stmt3->execute();

                    $conn->commit();
                    send_json(['success' => true, 'message' => 'Donation logged successfully and stock updated.']);
                } catch (Exception $e) {
                    $conn->rollback();
                    send_json(['success' => false, 'message' => 'Transaction failed: ' . $e->getMessage()], 500);
                }
                break;

            case 'get_requests':
                $stmt = $conn->prepare("SELECT r.*, p.name as patient_name FROM blood_requests r JOIN patients p ON r.patient_id = p.id ORDER BY r.created_at DESC");
                $stmt->execute();
                send_json(['success' => true, 'requests' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
                break;

            case 'add_request':
                $patient_id = intval($_POST['patient_id'] ?? 0);
                $blood_type = trim($_POST['blood_type'] ?? '');
                $units_required = floatval($_POST['units_required'] ?? 0.0);
                $urgent = isset($_POST['urgent']) ? 1 : 0;
                $notes = trim($_POST['notes'] ?? '');

                if ($patient_id <= 0 || empty($blood_type) || $units_required <= 0) {
                    send_json(['success' => false, 'message' => 'Please fill in all required fields.'], 400);
                }

                $stmt = $conn->prepare("INSERT INTO blood_requests (patient_id, blood_type, units_required, urgent, notes, status) VALUES (?, ?, ?, ?, ?, 'Pending')");
                $stmt->bind_param("isdds", $patient_id, $blood_type, $units_required, $urgent, $notes);
                $stmt->execute();
                send_json(['success' => true, 'message' => 'Blood request recorded successfully.']);
                break;

            case 'approve_request':
                $id = intval($_POST['id'] ?? 0);
                if ($id <= 0) {
                    send_json(['success' => false, 'message' => 'Invalid Request ID.'], 400);
                }

                $conn->begin_transaction();
                try {
                    // Lock request row
                    $stmt = $conn->prepare("SELECT blood_type, units_required, status FROM blood_requests WHERE id = ? FOR UPDATE");
                    $stmt->bind_param("i", $id);
                    $stmt->execute();
                    $req = $stmt->get_result()->fetch_assoc();

                    if (!$req) {
                        throw new Exception("Blood request not found.");
                    }
                    if ($req['status'] !== 'Pending') {
                        throw new Exception("Request is already processed.");
                    }

                    $blood_type = $req['blood_type'];
                    $units_required = floatval($req['units_required']);

                    // Lock inventory
                    $stmt2 = $conn->prepare("SELECT units_available FROM blood_inventory WHERE blood_type = ? FOR UPDATE");
                    $stmt2->bind_param("s", $blood_type);
                    $stmt2->execute();
                    $inv = $stmt2->get_result()->fetch_assoc();

                    $stock = $inv ? floatval($inv['units_available']) : 0.0;
                    if ($stock < $units_required) {
                        throw new Exception("Insufficient stock for {$blood_type}. Available: {$stock} units, Requested: {$units_required} units.");
                    }

                    // Deduct stock
                    $stmt3 = $conn->prepare("UPDATE blood_inventory SET units_available = units_available - ? WHERE blood_type = ?");
                    $stmt3->bind_param("ds", $units_required, $blood_type);
                    $stmt3->execute();

                    // Approve request
                    $stmt4 = $conn->prepare("UPDATE blood_requests SET status = 'Approved', approved_at = NOW() WHERE id = ?");
                    $stmt4->bind_param("i", $id);
                    $stmt4->execute();

                    $conn->commit();
                    send_json(['success' => true, 'message' => 'Blood request approved and inventory deducted.']);
                } catch (Exception $e) {
                    $conn->rollback();
                    send_json(['success' => false, 'message' => $e->getMessage()], 400);
                }
                break;

            case 'reject_request':
                $id = intval($_POST['id'] ?? 0);
                if ($id <= 0) {
                    send_json(['success' => false, 'message' => 'Invalid Request ID.'], 400);
                }

                $stmt = $conn->prepare("UPDATE blood_requests SET status = 'Rejected' WHERE id = ? AND status = 'Pending'");
                $stmt->bind_param("i", $id);
                $stmt->execute();

                if ($conn->affected_rows > 0) {
                    send_json(['success' => true, 'message' => 'Request rejected successfully.']);
                } else {
                    send_json(['success' => false, 'message' => 'Request not found or already processed.'], 400);
                }
                break;

            case 'get_inventory':
                $stmt = $conn->prepare("SELECT * FROM blood_inventory ORDER BY blood_type ASC");
                $stmt->execute();
                send_json(['success' => true, 'inventory' => $stmt->get_result()->fetch_all(MYSQLI_ASSOC)]);
                break;

            case 'update_inventory':
                $blood_type = trim($_POST['blood_type'] ?? '');
                $units_available = floatval($_POST['units_available'] ?? 0.0);

                if (empty($blood_type) || $units_available < 0) {
                    send_json(['success' => false, 'message' => 'Invalid details.'], 400);
                }

                $stmt = $conn->prepare("INSERT INTO blood_inventory (blood_type, units_available) VALUES (?, ?) ON DUPLICATE KEY UPDATE units_available = ?");
                $stmt->bind_param("sdd", $blood_type, $units_available, $units_available);
                $stmt->execute();
                send_json(['success' => true, 'message' => 'Inventory updated successfully.']);
                break;

            default:
                send_json(['success' => false, 'message' => 'Unknown API Endpoint.'], 404);
        }
    } catch (Exception $e) {
        send_json(['success' => false, 'message' => 'API Error: ' . $e->getMessage()], 500);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>JavaGoat Blood Bank Management System</title>
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- RemixIcon CDN -->
    <link href="https://cdn.jsdelivr.net/npm/remixicon@3.5.0/fonts/remixicon.css" rel="stylesheet">
    <!-- Chart.js CDN -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root {
            --primary: #e11d48; /* Premium Rose Red */
            --primary-dark: #be123c;
            --primary-light: #fff1f2;
            --secondary: #0f172a; /* Dark Slate */
            --secondary-light: #1e293b;
            --accent: #2563eb; /* Cobalt Blue */
            --accent-light: #dbeafe;
            --bg: #f8fafc;
            --card-bg: #ffffff;
            --text: #0f172a;
            --text-muted: #64748b;
            --border: #e2e8f0;
            --success: #10b981;
            --warning: #f59e0b;
            --radius: 12px;
            --shadow-sm: 0 1px 2px 0 rgb(0 0 0 / 0.05);
            --shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1), 0 2px 4px -2px rgb(0 0 0 / 0.1);
            --shadow-md: 0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1);
            --transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: 'Poppins', sans-serif;
        }

        body {
            background-color: var(--bg);
            color: var(--text);
            min-height: 100vh;
            overflow-x: hidden;
        }

        /* --- Custom Scrollbar --- */
        ::-webkit-scrollbar {
            width: 8px;
            height: 8px;
        }
        ::-webkit-scrollbar-track {
            background: var(--bg);
        }
        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 4px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }

        /* --------------------------------------------------------
           Login Page (Split-Screen Layout)
           -------------------------------------------------------- */
        .login-container {
            display: flex;
            min-height: 100vh;
            width: 100vw;
        }

        .login-hero {
            flex: 1.2;
            background: linear-gradient(135deg, var(--secondary) 0%, #1e1b4b 50%, var(--primary-dark) 100%);
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: flex-start;
            padding: 8% 6%;
            color: #ffffff;
            position: relative;
            overflow: hidden;
        }

        .login-hero::before {
            content: '';
            position: absolute;
            top: -20%;
            right: -20%;
            width: 60%;
            height: 60%;
            background: radial-gradient(circle, rgba(225, 29, 72, 0.15) 0%, transparent 70%);
            border-radius: 50%;
            filter: blur(40px);
        }

        .login-hero::after {
            content: '';
            position: absolute;
            bottom: -10%;
            left: -10%;
            width: 50%;
            height: 50%;
            background: radial-gradient(circle, rgba(37, 99, 235, 0.12) 0%, transparent 70%);
            border-radius: 50%;
            filter: blur(40px);
        }

        .hero-logo-box {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 40px;
            z-index: 2;
        }

        .hero-logo-box i {
            font-size: 3rem;
            color: var(--primary);
            text-shadow: 0 0 15px rgba(225, 29, 72, 0.6);
        }

        .hero-logo-box h1 {
            font-size: 2.2rem;
            font-weight: 700;
            letter-spacing: -0.5px;
            background: linear-gradient(to right, #ffffff, #f1f5f9);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .hero-tagline {
            font-size: 1.5rem;
            font-weight: 300;
            line-height: 1.6;
            margin-bottom: 24px;
            color: #e2e8f0;
            max-width: 550px;
            z-index: 2;
        }

        .hero-desc {
            font-size: 0.95rem;
            color: #94a3b8;
            max-width: 500px;
            z-index: 2;
            line-height: 1.6;
        }

        .hero-decoration-pills {
            display: flex;
            gap: 12px;
            margin-top: 50px;
            z-index: 2;
        }

        .hero-pill {
            padding: 8px 16px;
            background: rgba(255, 255, 255, 0.05);
            border: 1px border rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(5px);
            border-radius: 50px;
            font-size: 0.85rem;
            color: #cbd5e1;
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .hero-pill i {
            color: var(--primary);
        }

        .login-form-side {
            flex: 0.8;
            background-color: var(--card-bg);
            display: flex;
            flex-direction: column;
            justify-content: center;
            padding: 8%;
            box-shadow: -10px 0 30px rgba(0, 0, 0, 0.02);
            position: relative;
        }

        .form-header {
            margin-bottom: 35px;
        }

        .form-header h2 {
            font-size: 2rem;
            font-weight: 700;
            color: var(--secondary);
            margin-bottom: 8px;
        }

        .form-header p {
            color: var(--text-muted);
            font-size: 0.95rem;
        }

        .input-group {
            position: relative;
            margin-bottom: 24px;
        }

        .input-group label {
            display: block;
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--secondary-light);
            margin-bottom: 8px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .input-wrapper {
            position: relative;
        }

        .input-wrapper i {
            position: absolute;
            left: 16px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-muted);
            font-size: 1.2rem;
            transition: var(--transition);
        }

        .input-wrapper input {
            width: 100%;
            padding: 14px 16px 14px 48px;
            border: 1.5px solid var(--border);
            border-radius: var(--radius);
            font-size: 0.95rem;
            background-color: #f8fafc;
            color: var(--text);
            outline: none;
            transition: var(--transition);
        }

        .input-wrapper input:focus {
            border-color: var(--primary);
            background-color: #ffffff;
            box-shadow: 0 0 0 4px var(--primary-light);
        }

        .input-wrapper input:focus + i {
            color: var(--primary);
        }

        .login-btn {
            width: 100%;
            padding: 14px;
            background-color: var(--primary);
            border: none;
            border-radius: var(--radius);
            color: #ffffff;
            font-weight: 600;
            font-size: 1rem;
            cursor: pointer;
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 8px;
            box-shadow: 0 4px 12px rgba(225, 29, 72, 0.25);
            transition: var(--transition);
        }

        .login-btn:hover {
            background-color: var(--primary-dark);
            transform: translateY(-2px);
            box-shadow: 0 6px 16px rgba(225, 29, 72, 0.35);
        }

        .login-btn:active {
            transform: translateY(0);
        }

        .alert-error {
            background-color: var(--primary-light);
            border-left: 4px solid var(--primary);
            color: var(--primary-dark);
            padding: 14px 16px;
            border-radius: 8px;
            font-size: 0.9rem;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        /* --------------------------------------------------------
           Dashboard Layout (Sidebar + Main panel)
           -------------------------------------------------------- */
        .app-layout {
            display: flex;
            min-height: 100vh;
        }

        /* --- Sidebar --- */
        .sidebar {
            width: 260px;
            background-color: var(--secondary);
            color: #ffffff;
            padding: 24px;
            display: flex;
            flex-direction: column;
            position: fixed;
            top: 0;
            bottom: 0;
            left: 0;
            z-index: 100;
            transition: var(--transition);
        }

        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 10px;
            padding-bottom: 30px;
            border-bottom: 1px solid var(--secondary-light);
            margin-bottom: 24px;
        }

        .sidebar-brand i {
            color: var(--primary);
            font-size: 1.8rem;
        }

        .sidebar-brand span {
            font-weight: 700;
            font-size: 1.15rem;
            letter-spacing: -0.5px;
            background: linear-gradient(to right, #ffffff, #cbd5e1);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .sidebar-menu {
            list-style: none;
            display: flex;
            flex-direction: column;
            gap: 6px;
            flex: 1;
        }

        .menu-item a {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            color: #94a3b8;
            text-decoration: none;
            border-radius: var(--radius);
            font-size: 0.95rem;
            font-weight: 500;
            transition: var(--transition);
            position: relative;
        }

        .menu-item.active a,
        .menu-item a:hover {
            color: #ffffff;
            background-color: var(--secondary-light);
        }

        .menu-item.active a::before {
            content: '';
            position: absolute;
            left: 0;
            top: 25%;
            height: 50%;
            width: 4px;
            background-color: var(--primary);
            border-radius: 0 4px 4px 0;
        }

        .menu-item a i {
            font-size: 1.2rem;
        }

        .sidebar-badge {
            margin-left: auto;
            background-color: var(--primary);
            color: #ffffff;
            font-size: 0.75rem;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 20px;
        }

        .sidebar-footer {
            border-top: 1px solid var(--secondary-light);
            padding-top: 16px;
            margin-top: auto;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .user-profile {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .user-avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            background: linear-gradient(135deg, var(--primary) 0%, var(--accent) 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #ffffff;
            font-weight: 600;
        }

        .user-info h4 {
            font-size: 0.85rem;
            font-weight: 600;
            color: #f8fafc;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 140px;
        }

        .user-info p {
            font-size: 0.75rem;
            color: #94a3b8;
        }

        .logout-link {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #f43f5e;
            text-decoration: none;
            font-size: 0.85rem;
            font-weight: 600;
            padding: 8px 12px;
            border-radius: 8px;
            transition: var(--transition);
        }

        .logout-link:hover {
            background-color: rgba(244, 63, 94, 0.1);
        }

        /* --- Main Content Panel --- */
        .main-panel {
            flex: 1;
            margin-left: 260px;
            display: flex;
            flex-direction: column;
            min-height: 100vh;
            transition: var(--transition);
        }

        /* --- Top Header --- */
        .topbar {
            background-color: var(--card-bg);
            border-bottom: 1px solid var(--border);
            height: 70px;
            padding: 0 30px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: sticky;
            top: 0;
            z-index: 90;
        }

        .header-left {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .menu-toggle {
            display: none;
            font-size: 1.5rem;
            color: var(--secondary);
            cursor: pointer;
        }

        .topbar-title {
            font-size: 1.25rem;
            font-weight: 700;
            color: var(--secondary);
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 16px;
        }

        .btn-refresh {
            background: none;
            border: 1px solid var(--border);
            color: var(--text-muted);
            width: 40px;
            height: 40px;
            border-radius: 50%;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.1rem;
            transition: var(--transition);
        }

        .btn-refresh:hover {
            color: var(--primary);
            border-color: var(--primary);
            background-color: var(--primary-light);
        }

        .btn-refresh.spinning i {
            animation: spin 1s linear infinite;
        }

        @keyframes spin {
            100% { transform: rotate(360deg); }
        }

        /* --- Content Container --- */
        .content-body {
            padding: 30px;
            flex: 1;
        }

        .app-section {
            display: none;
        }

        .app-section.active {
            display: block;
            animation: fadeIn 0.4s ease;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        /* --------------------------------------------------------
           Dashboard Cards and Charts
           -------------------------------------------------------- */
        /* --- Stat Grid --- */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .stat-card {
            background-color: var(--card-bg);
            border-radius: var(--radius);
            padding: 24px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            transition: var(--transition);
        }

        .stat-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-md);
        }

        .stat-info h5 {
            font-size: 0.85rem;
            color: var(--text-muted);
            font-weight: 500;
            text-transform: uppercase;
            margin-bottom: 6px;
        }

        .stat-info h2 {
            font-size: 1.8rem;
            font-weight: 700;
            color: var(--secondary);
        }

        .stat-icon {
            width: 50px;
            height: 50px;
            border-radius: var(--radius);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
        }

        .stat-card:nth-child(1) .stat-icon { background: linear-gradient(135deg, rgba(225, 29, 72, 0.1) 0%, rgba(225, 29, 72, 0.2) 100%); color: var(--primary); }
        .stat-card:nth-child(2) .stat-icon { background: linear-gradient(135deg, rgba(37, 99, 235, 0.1) 0%, rgba(37, 99, 235, 0.2) 100%); color: var(--accent); }
        .stat-card:nth-child(3) .stat-icon { background: linear-gradient(135deg, rgba(16, 185, 129, 0.1) 0%, rgba(16, 185, 129, 0.2) 100%); color: var(--success); }
        .stat-card:nth-child(4) .stat-icon { background: linear-gradient(135deg, rgba(245, 158, 11, 0.1) 0%, rgba(245, 158, 11, 0.2) 100%); color: var(--warning); }
        .stat-card:nth-child(5) .stat-icon { background: linear-gradient(135deg, rgba(139, 92, 246, 0.1) 0%, rgba(139, 92, 246, 0.2) 100%); color: #8b5cf6; }
        .stat-card:nth-child(6) .stat-icon { background: linear-gradient(135deg, rgba(239, 68, 68, 0.1) 0%, rgba(239, 68, 68, 0.2) 100%); color: #ef4444; }

        /* --- Live Blood Inventory Stock Level Grid --- */
        .live-stock-title {
            font-size: 1.1rem;
            font-weight: 600;
            color: var(--secondary);
            margin-bottom: 16px;
        }

        .stock-level-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(115px, 1fr));
            gap: 15px;
            margin-bottom: 30px;
        }

        .stock-level-card {
            background-color: var(--card-bg);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 16px;
            text-align: center;
            box-shadow: var(--shadow-sm);
            transition: var(--transition);
        }

        .stock-level-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow);
        }

        .stock-blood-badge {
            display: inline-block;
            background-color: var(--primary-light);
            color: var(--primary);
            font-weight: 700;
            font-size: 1.25rem;
            width: 44px;
            height: 44px;
            line-height: 44px;
            border-radius: 50%;
            margin-bottom: 10px;
        }

        .stock-qty {
            font-size: 1.05rem;
            font-weight: 700;
            color: var(--secondary);
            margin-bottom: 8px;
        }

        .progress-bar-container {
            width: 100%;
            height: 6px;
            background-color: var(--border);
            border-radius: 3px;
            overflow: hidden;
            margin-bottom: 4px;
        }

        .progress-bar {
            height: 100%;
            border-radius: 3px;
            transition: width 0.8s ease;
        }

        .status-indicator {
            font-size: 0.7rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .status-critical { color: var(--primary); }
        .status-normal { color: var(--success); }

        /* --- Charts Grid --- */
        .charts-grid {
            display: grid;
            grid-template-columns: 1.5fr 1fr;
            gap: 24px;
            margin-bottom: 30px;
        }

        .chart-card {
            background-color: var(--card-bg);
            border-radius: var(--radius);
            padding: 24px;
            border: 1px solid var(--border);
            box-shadow: var(--shadow);
        }

        .chart-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .chart-header h3 {
            font-size: 1.05rem;
            font-weight: 600;
            color: var(--secondary);
        }

        .chart-container {
            position: relative;
            width: 100%;
            height: 320px;
        }

        /* --- Mini Tables Grid --- */
        .tables-split-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 24px;
        }

        .mini-table-card {
            background-color: var(--card-bg);
            border-radius: var(--radius);
            padding: 24px;
            border: 1px solid var(--border);
            box-shadow: var(--shadow);
        }

        .mini-table-card h3 {
            font-size: 1.05rem;
            font-weight: 600;
            color: var(--secondary);
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        /* --------------------------------------------------------
           Table and List Styling
           -------------------------------------------------------- */
        .panel-card {
            background-color: var(--card-bg);
            border-radius: var(--radius);
            border: 1px solid var(--border);
            box-shadow: var(--shadow);
            padding: 24px;
        }

        .panel-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 24px;
            flex-wrap: wrap;
            gap: 15px;
        }

        .search-box {
            display: flex;
            align-items: center;
            gap: 8px;
            background-color: #f8fafc;
            border: 1.5px solid var(--border);
            border-radius: var(--radius);
            padding: 10px 16px;
            min-width: 280px;
            max-width: 400px;
            transition: var(--transition);
        }

        .search-box:focus-within {
            border-color: var(--primary);
            background-color: #ffffff;
            box-shadow: 0 0 0 4px var(--primary-light);
        }

        .search-box i {
            color: var(--text-muted);
        }

        .search-box input {
            border: none;
            outline: none;
            background: none;
            width: 100%;
            font-size: 0.9rem;
            color: var(--text);
        }

        .btn-action {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 20px;
            background-color: var(--primary);
            color: #ffffff;
            border: none;
            border-radius: var(--radius);
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            transition: var(--transition);
            box-shadow: 0 4px 10px rgba(225, 29, 72, 0.2);
        }

        .btn-action:hover {
            background-color: var(--primary-dark);
            transform: translateY(-2px);
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        .table-custom {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 0.9rem;
        }

        .table-custom th {
            background-color: #f8fafc;
            padding: 14px 18px;
            font-weight: 600;
            color: var(--secondary-light);
            border-bottom: 1.5px solid var(--border);
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
        }

        .table-custom td {
            padding: 16px 18px;
            border-bottom: 1px solid var(--border);
            color: var(--text);
            vertical-align: middle;
        }

        .table-custom tbody tr {
            transition: var(--transition);
        }

        .table-custom tbody tr:hover {
            background-color: #f8fafc;
        }

        /* --- Badges --- */
        .badge-blood {
            display: inline-block;
            padding: 4px 8px;
            background-color: var(--primary-light);
            color: var(--primary);
            font-weight: 700;
            border-radius: 4px;
            font-size: 0.8rem;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 10px;
            font-size: 0.75rem;
            font-weight: 600;
            border-radius: 50px;
        }

        .status-badge.pending { background-color: #fef3c7; color: #d97706; }
        .status-badge.approved { background-color: #d1fae5; color: #059669; }
        .status-badge.rejected { background-color: #fee2e2; color: #dc2626; }

        .urgent-badge {
            background-color: #fee2e2;
            color: #ef4444;
            font-weight: 700;
            border-radius: 4px;
            font-size: 0.7rem;
            padding: 2px 6px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        /* --- Row buttons --- */
        .btn-row-action {
            width: 32px;
            height: 32px;
            border-radius: 6px;
            border: 1px solid var(--border);
            background: none;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 0.95rem;
            color: var(--text-muted);
            transition: var(--transition);
            margin-right: 4px;
        }

        .btn-row-action:hover {
            border-color: var(--primary);
            color: var(--primary);
            background-color: var(--primary-light);
        }

        .btn-row-action.edit-btn:hover {
            border-color: var(--accent);
            color: var(--accent);
            background-color: var(--accent-light);
        }

        .btn-row-action.delete-btn:hover {
            border-color: var(--primary);
            color: var(--primary);
            background-color: var(--primary-light);
        }

        .btn-row-action.approve-btn:hover {
            border-color: var(--success);
            color: var(--success);
            background-color: #ecfdf5;
        }

        .btn-row-action.reject-btn:hover {
            border-color: #f43f5e;
            color: #f43f5e;
            background-color: rgba(244, 63, 94, 0.05);
        }

        .empty-row-text {
            color: var(--text-muted);
            text-align: center;
            padding: 30px !important;
            font-style: italic;
        }

        /* --------------------------------------------------------
           Modal Popup Overlay & Content
           -------------------------------------------------------- */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background-color: rgba(15, 23, 42, 0.45);
            backdrop-filter: blur(4px);
            z-index: 1000;
            display: none;
            justify-content: center;
            align-items: center;
            opacity: 0;
            transition: opacity 0.3s ease;
        }

        .modal-overlay.active {
            display: flex;
            opacity: 1;
        }

        .modal-card {
            background-color: var(--card-bg);
            border-radius: var(--radius);
            width: 100%;
            max-width: 550px;
            box-shadow: 0 20px 25px -5px rgb(0 0 0 / 0.15), 0 8px 10px -6px rgb(0 0 0 / 0.15);
            border: 1px solid var(--border);
            transform: scale(0.95);
            transition: transform 0.3s ease;
            overflow: hidden;
        }

        .modal-overlay.active .modal-card {
            transform: scale(1);
        }

        .modal-header {
            padding: 20px 24px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .modal-header h3 {
            font-size: 1.15rem;
            font-weight: 600;
            color: var(--secondary);
        }

        .btn-close-modal {
            background: none;
            border: none;
            font-size: 1.3rem;
            color: var(--text-muted);
            cursor: pointer;
            transition: var(--transition);
        }

        .btn-close-modal:hover {
            color: var(--primary);
        }

        .modal-body {
            padding: 24px;
            max-height: 75vh;
            overflow-y: auto;
        }

        .modal-footer {
            padding: 16px 24px;
            border-top: 1px solid var(--border);
            background-color: #f8fafc;
            display: flex;
            justify-content: flex-end;
            gap: 12px;
        }

        /* --- Forms inside Modals --- */
        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }

        .form-full {
            grid-column: span 2;
        }

        .field-group {
            margin-bottom: 16px;
        }

        .field-group label {
            display: block;
            font-size: 0.8rem;
            font-weight: 600;
            color: var(--secondary-light);
            margin-bottom: 6px;
        }

        .field-input {
            width: 100%;
            padding: 10px 14px;
            border: 1.5px solid var(--border);
            border-radius: 8px;
            font-size: 0.9rem;
            color: var(--text);
            outline: none;
            transition: var(--transition);
        }

        .field-input:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px var(--primary-light);
        }

        textarea.field-input {
            resize: vertical;
            min-height: 80px;
        }

        .btn-secondary {
            padding: 10px 18px;
            background-color: #ffffff;
            border: 1.5px solid var(--border);
            color: var(--text-muted);
            font-weight: 600;
            border-radius: var(--radius);
            cursor: pointer;
            font-size: 0.9rem;
            transition: var(--transition);
        }

        .btn-secondary:hover {
            background-color: #f1f5f9;
            color: var(--secondary);
            border-color: #cbd5e1;
        }

        .form-checkbox-group {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 10px;
        }

        .form-checkbox-group input {
            width: 18px;
            height: 18px;
            accent-color: var(--primary);
            cursor: pointer;
        }

        /* --------------------------------------------------------
           Toasts & Notifications System
           -------------------------------------------------------- */
        #toast-container {
            position: fixed;
            top: 24px;
            right: 24px;
            z-index: 9999;
            display: flex;
            flex-direction: column;
            gap: 12px;
            max-width: 380px;
            width: calc(100% - 48px);
        }

        .toast-item {
            background-color: var(--card-bg);
            border-radius: 8px;
            padding: 14px 18px;
            box-shadow: 0 10px 15px -3px rgb(0 0 0 / 0.1), 0 4px 6px -4px rgb(0 0 0 / 0.1);
            border-left: 5px solid #cbd5e1;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            animation: slideIn 0.3s cubic-bezier(0.16, 1, 0.3, 1);
            transition: transform 0.3s, opacity 0.3s;
        }

        .toast-item.success { border-left-color: var(--success); }
        .toast-item.error { border-left-color: var(--primary); }
        .toast-item.info { border-left-color: var(--accent); }

        .toast-icon {
            font-size: 1.25rem;
        }
        .toast-item.success .toast-icon { color: var(--success); }
        .toast-item.error .toast-icon { color: var(--primary); }
        .toast-item.info .toast-icon { color: var(--accent); }

        .toast-body {
            flex: 1;
        }

        .toast-title {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--secondary);
            margin-bottom: 2px;
        }

        .toast-desc {
            font-size: 0.8rem;
            color: var(--text-muted);
            line-height: 1.4;
        }

        @keyframes slideIn {
            from { transform: translateX(100px); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }

        /* --------------------------------------------------------
           Mobile Responsiveness & Hamburger Actions
           -------------------------------------------------------- */
        @media (max-width: 1024px) {
            .charts-grid {
                grid-template-columns: 1fr;
            }
            .tables-split-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 768px) {
            .login-container {
                flex-direction: column;
            }
            .login-hero {
                padding: 40px 24px;
                flex: none;
            }
            .login-hero-decoration-pills {
                margin-top: 20px;
            }
            .login-form-side {
                padding: 40px 24px;
                flex: 1;
            }
            .sidebar {
                transform: translateX(-100%);
            }
            .sidebar.active {
                transform: translateX(0);
            }
            .main-panel {
                margin-left: 0;
            }
            .menu-toggle {
                display: block;
            }
            .topbar {
                padding: 0 20px;
            }
            .content-body {
                padding: 20px;
            }
            .form-grid {
                grid-template-columns: 1fr;
            }
            .form-grid > * {
                grid-column: span 1 !important;
            }
            .sidebar-overlay {
                position: fixed;
                top: 0;
                left: 0;
                right: 0;
                bottom: 0;
                background-color: rgba(15, 23, 42, 0.4);
                backdrop-filter: blur(2px);
                z-index: 95;
                display: none;
            }
            .sidebar-overlay.active {
                display: block;
            }
        }
    </style>
</head>
<body>

    <!-- Toast Notifications Root -->
    <div id="toast-container"></div>

    <?php if (!isset($_SESSION['user_id'])): ?>
    <!-- --------------------------------------------------------
         SPLIT LOGIN VIEW (NOT AUTHENTICATED)
         -------------------------------------------------------- -->
    <div class="login-container">
        <div class="login-hero">
            <div class="hero-logo-box">
                <i class="ri-drop-fill"></i>
                <h1>JavaGoat BMS</h1>
            </div>
            <h2 class="hero-tagline">Secure &amp; Reliable Blood Bank Operations Management.</h2>
            <p class="hero-desc">Connecting donors with patients through high-performance data modeling, transactional safety, and responsive inventory controls.</p>
            
            <div class="hero-decoration-pills">
                <div class="hero-pill">
                    <i class="ri-shield-check-fill"></i> Prepared SQL Statements
                </div>
                <div class="hero-pill">
                    <i class="ri-loop-left-line"></i> Transaction Safe
                </div>
                <div class="hero-pill">
                    <i class="ri-device-line"></i> Fully Responsive SPA
                </div>
            </div>
        </div>

        <div class="login-form-side">
            <div class="form-header">
                <h2>Welcome Back</h2>
                <p>Please enter your administrator credentials to continue.</p>
            </div>

            <?php if ($login_error): ?>
                <div class="alert-error">
                    <i class="ri-error-warning-fill"></i>
                    <span><?= htmlspecialchars($login_error) ?></span>
                </div>
            <?php endif; ?>

            <form method="POST" action="index.php">
                <input type="hidden" name="action" value="login">
                <div class="input-group">
                    <label for="username">Username</label>
                    <div class="input-wrapper">
                        <input type="text" id="username" name="username" placeholder="e.g., admin" required>
                        <i class="ri-user-line"></i>
                    </div>
                </div>

                <div class="input-group">
                    <label for="password">Password</label>
                    <div class="input-wrapper">
                        <input type="password" id="password" name="password" placeholder="••••••••" required>
                        <i class="ri-lock-line"></i>
                    </div>
                </div>

                <button type="submit" class="login-btn">
                    <span>Log In</span>
                    <i class="ri-arrow-right-line"></i>
                </button>
            </form>
        </div>
    </div>

    <?php else: ?>
    <!-- --------------------------------------------------------
         MAIN APPLICATION SPA VIEW (AUTHENTICATED)
         -------------------------------------------------------- -->
    <div class="app-layout">
        <!-- Sidebar overlay for mobile mobile toggle -->
        <div class="sidebar-overlay" id="sidebar-overlay" onclick="toggleSidebar(false)"></div>

        <!-- Sidebar Navigation -->
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-brand">
                <i class="ri-drop-fill"></i>
                <span>JavaGoat BMS</span>
            </div>

            <ul class="sidebar-menu">
                <li class="menu-item active" data-section="dashboard">
                    <a href="javascript:void(0)" onclick="switchSection('dashboard')">
                        <i class="ri-dashboard-3-line"></i>
                        <span>Dashboard</span>
                    </a>
                </li>
                <li class="menu-item" data-section="inventory">
                    <a href="javascript:void(0)" onclick="switchSection('inventory')">
                        <i class="ri-database-line"></i>
                        <span>Inventory</span>
                    </a>
                </li>
                <li class="menu-item" data-section="donors">
                    <a href="javascript:void(0)" onclick="switchSection('donors')">
                        <i class="ri-heart-add-line"></i>
                        <span>Donors</span>
                    </a>
                </li>
                <li class="menu-item" data-section="donations">
                    <a href="javascript:void(0)" onclick="switchSection('donations')">
                        <i class="ri-gift-line"></i>
                        <span>Donations</span>
                    </a>
                </li>
                <li class="menu-item" data-section="patients">
                    <a href="javascript:void(0)" onclick="switchSection('patients')">
                        <i class="ri-pulse-line"></i>
                        <span>Patients</span>
                    </a>
                </li>
                <li class="menu-item" data-section="requests">
                    <a href="javascript:void(0)" onclick="switchSection('requests')">
                        <i class="ri-hand-coin-line"></i>
                        <span>Requests</span>
                        <span id="sidebar-pending-badge" class="sidebar-badge" style="display:none;">0</span>
                    </a>
                </li>
            </ul>

            <div class="sidebar-footer">
                <div class="user-profile">
                    <div class="user-avatar">
                        <?= strtoupper(substr($_SESSION['name'], 0, 1)) ?>
                    </div>
                    <div class="user-info">
                        <h4><?= htmlspecialchars($_SESSION['name']) ?></h4>
                        <p><?= htmlspecialchars($_SESSION['role']) ?></p>
                    </div>
                </div>
                <a href="index.php?logout=1" class="logout-link">
                    <i class="ri-logout-box-r-line"></i>
                    <span>Log Out</span>
                </a>
            </div>
        </aside>

        <!-- Main Content -->
        <main class="main-panel">
            <!-- Topbar -->
            <header class="topbar">
                <div class="header-left">
                    <div class="menu-toggle" onclick="toggleSidebar(true)">
                        <i class="ri-menu-2-line"></i>
                    </div>
                    <h1 class="topbar-title" id="page-title">Dashboard</h1>
                </div>

                <div class="header-actions">
                    <button class="btn-refresh" id="btn-refresh" onclick="refreshActiveData()" title="Sync DB">
                        <i class="ri-refresh-line"></i>
                    </button>
                </div>
            </header>

            <div class="content-body">
                <!-- ====================================================
                     1. DASHBOARD VIEW
                     ==================================================== -->
                <section id="section-dashboard" class="app-section active">
                    <!-- Cards Grid -->
                    <div class="stats-grid">
                        <div class="stat-card">
                            <div class="stat-info">
                                <h5 id="donor-card-title">Total Donors</h5>
                                <h2 id="total-donors-val">0</h2>
                            </div>
                            <div class="stat-icon"><i class="ri-heart-line"></i></div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-info">
                                <h5>Total Patients</h5>
                                <h2 id="total-patients-val">0</h2>
                            </div>
                            <div class="stat-icon"><i class="ri-user-follow-line"></i></div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-info">
                                <h5>Total Stock (Units)</h5>
                                <h2 id="total-stock-val">0.0</h2>
                            </div>
                            <div class="stat-icon"><i class="ri-database-2-line"></i></div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-info">
                                <h5>Pending Requests</h5>
                                <h2 id="total-pending-val" style="color: var(--primary);">0</h2>
                            </div>
                            <div class="stat-icon"><i class="ri-alert-line"></i></div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-info">
                                <h5>30-Day Donations</h5>
                                <h2 id="total-donations30-val">0</h2>
                            </div>
                            <div class="stat-icon"><i class="ri-history-line"></i></div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-info">
                                <h5>Critical Stock Alert</h5>
                                <h2 id="total-critical-val">0</h2>
                            </div>
                            <div class="stat-icon"><i class="ri-error-warning-line"></i></div>
                        </div>
                    </div>

                    <!-- Live Blood Level indicators -->
                    <h4 class="live-stock-title">Live Blood Stock Monitor (Threshold: 5.00 units)</h4>
                    <div class="stock-level-grid" id="dashboard-stock-grid">
                        <!-- Populated by JavaScript -->
                    </div>

                    <!-- Charts Split -->
                    <div class="charts-grid">
                        <div class="chart-card">
                            <div class="chart-header">
                                <h3>Monthly Donations vs Requests Activity</h3>
                            </div>
                            <div class="chart-container">
                                <canvas id="chartActivity"></canvas>
                            </div>
                        </div>
                        <div class="chart-card">
                            <div class="chart-header">
                                <h3>Total Donation Share By Blood Type</h3>
                            </div>
                            <div class="chart-container">
                                <canvas id="chartDistribution"></canvas>
                            </div>
                        </div>
                    </div>

                    <!-- Small lists -->
                    <div class="tables-split-grid">
                        <div class="mini-table-card">
                            <h3><i class="ri-gift-line" style="color:var(--primary);"></i> Recent Donations</h3>
                            <div class="table-responsive">
                                <table class="table-custom">
                                    <thead>
                                        <tr>
                                            <th>Donor</th>
                                            <th>Blood Type</th>
                                            <th>Units</th>
                                            <th>Date</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dashboard-donations-tbody">
                                        <!-- Render dynamic items -->
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="mini-table-card">
                            <h3><i class="ri-hand-coin-line" style="color:var(--warning);"></i> Active Requests</h3>
                            <div class="table-responsive">
                                <table class="table-custom">
                                    <thead>
                                        <tr>
                                            <th>Patient</th>
                                            <th>Type</th>
                                            <th>Req. Units</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody id="dashboard-requests-tbody">
                                        <!-- Render dynamic items -->
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- ====================================================
                     2. INVENTORY VIEW
                     ==================================================== -->
                <section id="section-inventory" class="app-section">
                    <div class="panel-card">
                        <div class="panel-header">
                            <div>
                                <h3 style="font-size: 1.1rem; font-weight: 600; color: var(--secondary)">Blood Inventory Levels</h3>
                                <p style="color: var(--text-muted); font-size: 0.85rem;">Modify available reserves and check update timestamps.</p>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table-custom">
                                <thead>
                                    <tr>
                                        <th>Blood Type</th>
                                        <th>Available Units</th>
                                        <th>Stock Status</th>
                                        <th>Last Updated</th>
                                        <th style="text-align: right;">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="inventory-tbody">
                                    <!-- Rendered dynamically -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- ====================================================
                     3. DONORS VIEW
                     ==================================================== -->
                <section id="section-donors" class="app-section">
                    <div class="panel-card">
                        <div class="panel-header">
                            <div class="search-box">
                                <i class="ri-search-line"></i>
                                <input type="text" id="donor-search-input" placeholder="Search by name or blood type..." oninput="fetchDonors()">
                            </div>
                            <button class="btn-action" onclick="openDonorModal('add')">
                                <i class="ri-user-add-line"></i>
                                <span>Register Donor</span>
                            </button>
                        </div>
                        <div class="table-responsive">
                            <table class="table-custom">
                                <thead>
                                    <tr>
                                        <th>Name</th>
                                        <th>Age/Gender</th>
                                        <th>Blood Type</th>
                                        <th>Contact Details</th>
                                        <th>Residence</th>
                                        <th>Last Donated</th>
                                        <th style="text-align: right;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="donors-tbody">
                                    <!-- Rendered dynamically -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- ====================================================
                     4. DONATIONS VIEW
                     ==================================================== -->
                <section id="section-donations" class="app-section">
                    <div class="panel-card">
                        <div class="panel-header">
                            <div>
                                <h3 style="font-size: 1.1rem; font-weight: 600; color: var(--secondary)">Blood Donation Registry</h3>
                                <p style="color: var(--text-muted); font-size: 0.85rem;">Record volunteer contributions to increase blood repositories.</p>
                            </div>
                            <button class="btn-action" onclick="openDonationModal()">
                                <i class="ri-add-circle-line"></i>
                                <span>Record Donation</span>
                            </button>
                        </div>
                        <div class="table-responsive">
                            <table class="table-custom">
                                <thead>
                                    <tr>
                                        <th>Donor Name</th>
                                        <th>Blood Type</th>
                                        <th>Units Logged</th>
                                        <th>Date of Donation</th>
                                        <th>Remarks</th>
                                    </tr>
                                </thead>
                                <tbody id="donations-tbody">
                                    <!-- Rendered dynamically -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- ====================================================
                     5. PATIENTS VIEW
                     ==================================================== -->
                <section id="section-patients" class="app-section">
                    <div class="panel-card">
                        <div class="panel-header">
                            <div class="search-box">
                                <i class="ri-search-line"></i>
                                <input type="text" id="patient-search-input" placeholder="Search by patient name..." oninput="fetchPatients()">
                            </div>
                            <button class="btn-action" onclick="openPatientModal('add')">
                                <i class="ri-user-shared-line"></i>
                                <span>Register Patient</span>
                            </button>
                        </div>
                        <div class="table-responsive">
                            <table class="table-custom">
                                <thead>
                                    <tr>
                                        <th>Patient Name</th>
                                        <th>Age/Gender</th>
                                        <th>Blood Type</th>
                                        <th>Phone</th>
                                        <th>Medical Condition</th>
                                        <th>Home Address</th>
                                        <th style="text-align: right;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody id="patients-tbody">
                                    <!-- Rendered dynamically -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <!-- ====================================================
                     6. BLOOD REQUESTS VIEW
                     ==================================================== -->
                <section id="section-requests" class="app-section">
                    <div class="panel-card">
                        <div class="panel-header">
                            <div>
                                <h3 style="font-size: 1.1rem; font-weight: 600; color: var(--secondary)">Blood Requisitions &amp; Approvals</h3>
                                <p style="color: var(--text-muted); font-size: 0.85rem;">Manage hospital requests, evaluate stocks, and issue blood safely.</p>
                            </div>
                            <button class="btn-action" onclick="openRequestModal()">
                                <i class="ri-hand-coin-line"></i>
                                <span>Create Requisition</span>
                            </button>
                        </div>
                        <div class="table-responsive">
                            <table class="table-custom">
                                <thead>
                                    <tr>
                                        <th>Patient Name</th>
                                        <th>Blood Type</th>
                                        <th>Requested Volume</th>
                                        <th>Requisition Status</th>
                                        <th>Logged Time</th>
                                        <th>Approved/Closed</th>
                                        <th style="text-align: right;">Decision Controls</th>
                                    </tr>
                                </thead>
                                <tbody id="requests-tbody">
                                    <!-- Rendered dynamically -->
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>
        </main>
    </div>

    <!-- ====================================================
         DYNAMIC ACTION MODALS
         ==================================================== -->

    <!-- Inventory Edit Modal -->
    <div class="modal-overlay" id="inventory-modal">
        <div class="modal-card">
            <div class="modal-header">
                <h3>Update Blood Units Stock</h3>
                <button class="btn-close-modal" onclick="closeModal('inventory-modal')"><i class="ri-close-line"></i></button>
            </div>
            <form id="inventory-form" onsubmit="saveInventory(event)">
                <div class="modal-body">
                    <div class="field-group">
                        <label>Blood Group</label>
                        <input type="text" id="inv-blood-type" class="field-input" readonly style="background-color:#f1f5f9; font-weight:700;">
                    </div>
                    <div class="field-group">
                        <label for="inv-units">Current Quantity (Units)</label>
                        <input type="number" step="0.01" min="0" id="inv-units" class="field-input" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeModal('inventory-modal')">Cancel</button>
                    <button type="submit" class="btn-action">Update Levels</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Donor Registry Modal (Add & Edit) -->
    <div class="modal-overlay" id="donor-modal">
        <div class="modal-card">
            <div class="modal-header">
                <h3 id="donor-modal-title">Register Blood Donor</h3>
                <button class="btn-close-modal" onclick="closeModal('donor-modal')"><i class="ri-close-line"></i></button>
            </div>
            <form id="donor-form" onsubmit="saveDonor(event)">
                <input type="hidden" id="donor-id">
                <div class="modal-body">
                    <div class="form-grid">
                        <div class="field-group form-full">
                            <label for="donor-name">Donor Full Name</label>
                            <input type="text" id="donor-name" class="field-input" required>
                        </div>
                        <div class="field-group">
                            <label for="donor-age">Age (Years)</label>
                            <input type="number" min="1" max="120" id="donor-age" class="field-input" required>
                        </div>
                        <div class="field-group">
                            <label for="donor-gender">Gender</label>
                            <select id="donor-gender" class="field-input" required>
                                <option value="">Select Gender</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="field-group">
                            <label for="donor-blood-type">Blood Type</label>
                            <select id="donor-blood-type" class="field-input" required>
                                <option value="">Select Group</option>
                                <option value="A+">A+</option>
                                <option value="A-">A-</option>
                                <option value="B+">B+</option>
                                <option value="B-">B-</option>
                                <option value="AB+">AB+</option>
                                <option value="AB-">AB-</option>
                                <option value="O+">O+</option>
                                <option value="O-">O-</option>
                            </select>
                        </div>
                        <div class="field-group">
                            <label for="donor-phone">Phone Number</label>
                            <input type="text" id="donor-phone" class="field-input" required>
                        </div>
                        <div class="field-group form-full">
                            <label for="donor-email">Email Address</label>
                            <input type="email" id="donor-email" class="field-input" required>
                        </div>
                        <div class="field-group form-full">
                            <label for="donor-address">Home Address</label>
                            <textarea id="donor-address" class="field-input" required></textarea>
                        </div>
                        <div class="field-group form-full">
                            <label for="donor-last-donation">Last Donation Date (Optional)</label>
                            <input type="date" id="donor-last-donation" class="field-input">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeModal('donor-modal')">Cancel</button>
                    <button type="submit" class="btn-action">Save Details</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Patient Registry Modal (Add & Edit) -->
    <div class="modal-overlay" id="patient-modal">
        <div class="modal-card">
            <div class="modal-header">
                <h3 id="patient-modal-title">Register Patient</h3>
                <button class="btn-close-modal" onclick="closeModal('patient-modal')"><i class="ri-close-line"></i></button>
            </div>
            <form id="patient-form" onsubmit="savePatient(event)">
                <input type="hidden" id="patient-id">
                <div class="modal-body">
                    <div class="form-grid">
                        <div class="field-group form-full">
                            <label for="patient-name">Patient Full Name</label>
                            <input type="text" id="patient-name" class="field-input" required>
                        </div>
                        <div class="field-group">
                            <label for="patient-age">Age</label>
                            <input type="number" min="1" max="120" id="patient-age" class="field-input" required>
                        </div>
                        <div class="field-group">
                            <label for="patient-gender">Gender</label>
                            <select id="patient-gender" class="field-input" required>
                                <option value="">Select Gender</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                        <div class="field-group">
                            <label for="patient-blood-type">Blood Type</label>
                            <select id="patient-blood-type" class="field-input" required>
                                <option value="">Select Group</option>
                                <option value="A+">A+</option>
                                <option value="A-">A-</option>
                                <option value="B+">B+</option>
                                <option value="B-">B-</option>
                                <option value="AB+">AB+</option>
                                <option value="AB-">AB-</option>
                                <option value="O+">O+</option>
                                <option value="O-">O-</option>
                            </select>
                        </div>
                        <div class="field-group">
                            <label for="patient-phone">Phone Number</label>
                            <input type="text" id="patient-phone" class="field-input" required>
                        </div>
                        <div class="field-group form-full">
                            <label for="patient-disease">Diagnosis / Disease</label>
                            <input type="text" id="patient-disease" class="field-input" required placeholder="e.g., Severe Anemia">
                        </div>
                        <div class="field-group form-full">
                            <label for="patient-address">Residential Address</label>
                            <textarea id="patient-address" class="field-input" required></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeModal('patient-modal')">Cancel</button>
                    <button type="submit" class="btn-action">Save Details</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Record Donation Modal -->
    <div class="modal-overlay" id="donation-modal">
        <div class="modal-card">
            <div class="modal-header">
                <h3>Record New Blood Donation</h3>
                <button class="btn-close-modal" onclick="closeModal('donation-modal')"><i class="ri-close-line"></i></button>
            </div>
            <form id="donation-form" onsubmit="saveDonation(event)">
                <div class="modal-body">
                    <div class="field-group">
                        <label for="don-donor-id">Select Registered Donor</label>
                        <select id="don-donor-id" class="field-input" required onchange="handleDonorSelectionChange()">
                            <option value="">Choose Donor...</option>
                            <!-- Populated dynamically with data-bloodtype attributes -->
                        </select>
                    </div>
                    <div class="form-grid">
                        <div class="field-group">
                            <label>Blood Type (Autofilled)</label>
                            <input type="text" id="don-blood-type" class="field-input" readonly style="background-color:#f1f5f9; font-weight:700;">
                        </div>
                        <div class="field-group">
                            <label for="don-units">Quantity (Units)</label>
                            <input type="number" step="0.01" min="0.1" max="10" id="don-units" class="field-input" required placeholder="e.g., 1.0">
                        </div>
                        <div class="field-group form-full">
                            <label for="don-date">Date of Donation</label>
                            <input type="date" id="don-date" class="field-input" required>
                        </div>
                        <div class="field-group form-full">
                            <label for="don-notes">Donation Notes / Vitals</label>
                            <textarea id="don-notes" class="field-input" placeholder="e.g., Temp: 98.6F, BP: 120/80"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeModal('donation-modal')">Cancel</button>
                    <button type="submit" class="btn-action">Log Contribution</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Create Request Modal -->
    <div class="modal-overlay" id="request-modal">
        <div class="modal-card">
            <div class="modal-header">
                <h3>Log Blood Requisition</h3>
                <button class="btn-close-modal" onclick="closeModal('request-modal')"><i class="ri-close-line"></i></button>
            </div>
            <form id="request-form" onsubmit="saveRequest(event)">
                <div class="modal-body">
                    <div class="field-group">
                        <label for="req-patient-id">Select Registered Patient</label>
                        <select id="req-patient-id" class="field-input" required onchange="handlePatientSelectionChange()">
                            <option value="">Choose Patient...</option>
                            <!-- Populated dynamically with data-bloodtype attributes -->
                        </select>
                    </div>
                    <div class="form-grid">
                        <div class="field-group">
                            <label>Blood Type (Autofilled)</label>
                            <input type="text" id="req-blood-type" class="field-input" readonly style="background-color:#f1f5f9; font-weight:700;">
                        </div>
                        <div class="field-group">
                            <label for="req-units">Units Required</label>
                            <input type="number" step="0.01" min="0.1" id="req-units" class="field-input" required placeholder="e.g. 2.0">
                        </div>
                        <div class="field-group form-full">
                            <div class="form-checkbox-group">
                                <input type="checkbox" id="req-urgent">
                                <label for="req-urgent" style="margin-bottom:0; font-size:0.9rem; cursor:pointer;">Mark as URGENT (Critical Priority)</label>
                            </div>
                        </div>
                        <div class="field-group form-full">
                            <label for="req-notes">Clinical Notes / Indication</label>
                            <textarea id="req-notes" class="field-input" placeholder="e.g., Scheduled surgery, hemoglobin critical"></textarea>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn-secondary" onclick="closeModal('request-modal')">Cancel</button>
                    <button type="submit" class="btn-action">Log Request</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ====================================================
         FRONTEND JAVASCRIPT
         ==================================================== -->
    <script>
        // Memory variables to cache lists for dropdown options
        let allDonorsCache = [];
        let allPatientsCache = [];

        // Global Charts tracking
        let activityChartInstance = null;
        let distributionChartInstance = null;

        // Current Active SPA Section
        let activeSection = 'dashboard';

        // Initialize App on DOM Load
        document.addEventListener('DOMContentLoaded', () => {
            // Load initial view
            refreshActiveData();
            
            // Set current date on forms
            document.getElementById('don-date').valueAsDate = new Date();
        });

        // --------------------------------------------------------
        // Toast Notification System
        // --------------------------------------------------------
        function showToast(title, desc, type = 'info') {
            const container = document.getElementById('toast-container');
            
            const toast = document.createElement('div');
            toast.className = `toast-item ${type}`;

            let icon = 'ri-information-line';
            if (type === 'success') icon = 'ri-checkbox-circle-line';
            if (type === 'error') icon = 'ri-error-warning-line';

            toast.innerHTML = `
                <div class="toast-icon"><i class="${icon}"></i></div>
                <div class="toast-body">
                    <div class="toast-title">${title}</div>
                    <div class="toast-desc">${desc}</div>
                </div>
            `;

            container.appendChild(toast);

            // Remove toast after 4s
            setTimeout(() => {
                toast.style.opacity = '0';
                toast.style.transform = 'translateY(-10px)';
                setTimeout(() => {
                    toast.remove();
                }, 300);
            }, 4000);
        }

        // --------------------------------------------------------
        // Layout and Mobile Actions
        // --------------------------------------------------------
        function toggleSidebar(show) {
            const sidebar = document.getElementById('sidebar');
            const overlay = document.getElementById('sidebar-overlay');
            if (show) {
                sidebar.classList.add('active');
                overlay.classList.add('active');
            } else {
                sidebar.classList.remove('active');
                overlay.classList.remove('active');
            }
        }

        function switchSection(sectionId) {
            activeSection = sectionId;
            
            // Toggle active sidebar link
            document.querySelectorAll('.sidebar-menu .menu-item').forEach(li => {
                li.classList.remove('active');
                if (li.getAttribute('data-section') === sectionId) {
                    li.classList.add('active');
                }
            });

            // Toggle active section block
            document.querySelectorAll('.app-section').forEach(sec => {
                sec.classList.remove('active');
            });
            document.getElementById(`section-${sectionId}`).classList.add('active');

            // Set top header title
            const titles = {
                'dashboard': 'Dashboard Metrics',
                'inventory': 'Blood Stock Levels',
                'donors': 'Donor Directory',
                'donations': 'Donation Registry',
                'patients': 'Patient Directory',
                'requests': 'Blood Requests & Requisitions'
            };
            document.getElementById('page-title').innerText = titles[sectionId] || 'Blood Bank System';

            // Close mobile sidebar if open
            toggleSidebar(false);

            // Fetch details for the newly active view
            refreshActiveData();
        }

        // Global Sync Action
        function refreshActiveData() {
            const btn = document.getElementById('btn-refresh');
            btn.classList.add('spinning');
            
            let promise;
            if (activeSection === 'dashboard') {
                promise = fetchStats();
            } else if (activeSection === 'inventory') {
                promise = fetchInventory();
            } else if (activeSection === 'donors') {
                promise = fetchDonors();
            } else if (activeSection === 'donations') {
                promise = fetchDonations();
            } else if (activeSection === 'patients') {
                promise = fetchPatients();
            } else if (activeSection === 'requests') {
                promise = fetchRequests();
            }

            Promise.all([promise, syncBadgeCount()]).finally(() => {
                setTimeout(() => {
                    btn.classList.remove('spinning');
                }, 400);
            });
        }

        // Sync Requisition badge inside sidebar
        function syncBadgeCount() {
            return fetch('index.php?api=stats')
                .then(res => res.json())
                .then(res => {
                    if (res.success) {
                        const badge = document.getElementById('sidebar-pending-badge');
                        const count = res.totals.pending_requests;
                        if (count > 0) {
                            badge.innerText = count;
                            badge.style.display = 'inline-block';
                        } else {
                            badge.style.display = 'none';
                        }
                    }
                }).catch(err => console.error("Error updating badges:", err));
        }

        // --------------------------------------------------------
        // Dashboard Stats & Visualizations
        // --------------------------------------------------------
        function fetchStats() {
            return fetch('index.php?api=stats')
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        // Card numbers
                        document.getElementById('total-donors-val').innerText = data.totals.donors;
                        document.getElementById('total-patients-val').innerText = data.totals.patients;
                        document.getElementById('total-stock-val').innerText = data.totals.units.toFixed(2);
                        document.getElementById('total-pending-val').innerText = data.totals.pending_requests;
                        document.getElementById('total-donations30-val').innerText = data.totals.donations_30days;
                        document.getElementById('total-critical-val').innerText = data.totals.critical_stock;

                        // Stocks progress bars
                        renderDashboardStock(data.inventory);

                        // Render Charts
                        renderCharts(data.charts);

                        // Load mini tables
                        loadMiniTables();
                    } else {
                        showToast('Stats Fail', data.message, 'error');
                    }
                }).catch(err => {
                    showToast('Connection Error', 'Could not sync dashboard dashboard stats.', 'error');
                });
        }

        function renderDashboardStock(inventory) {
            const container = document.getElementById('dashboard-stock-grid');
            container.innerHTML = '';
            
            inventory.forEach(item => {
                const qty = parseFloat(item.units_available);
                const isCritical = qty < 5.00;
                
                // Calculate percentage out of maximum (e.g. 50 units for progress bar 100%)
                const percentage = Math.min((qty / 50.00) * 100, 100);
                
                const card = document.createElement('div');
                card.className = 'stock-level-card';
                card.innerHTML = `
                    <div class="stock-blood-badge">${item.blood_type}</div>
                    <div class="stock-qty">${qty.toFixed(2)} U</div>
                    <div class="progress-bar-container">
                        <div class="progress-bar" style="width: ${percentage}%; background-color: ${isCritical ? 'var(--primary)' : 'var(--success)'};"></div>
                    </div>
                    <div class="status-indicator ${isCritical ? 'status-critical' : 'status-normal'}">
                        ${isCritical ? '<i class="ri-alert-fill"></i> Critical' : '<i class="ri-checkbox-circle-fill"></i> Good'}
                    </div>
                `;
                container.appendChild(card);
            });
        }

        function renderCharts(chartData) {
            // 1. Bar Chart Activity (Monthly Donations vs Requests)
            const ctxActivity = document.getElementById('chartActivity').getContext('2d');
            if (activityChartInstance) activityChartInstance.destroy();
            activityChartInstance = new Chart(ctxActivity, {
                type: 'bar',
                data: {
                    labels: chartData.labels,
                    datasets: [
                        {
                            label: 'Donations (Units)',
                            data: chartData.donations,
                            backgroundColor: '#e11d48',
                            borderRadius: 6
                        },
                        {
                            label: 'Requisitions (Units)',
                            data: chartData.requests,
                            backgroundColor: '#2563eb',
                            borderRadius: 6
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: { beginAtZero: true, grid: { color: '#f1f5f9' } },
                        x: { grid: { display: false } }
                    },
                    plugins: {
                        legend: { position: 'bottom', labels: { boxWidth: 12, font: { family: 'Poppins' } } }
                    }
                }
            });

            // 2. Doughnut Chart distribution
            const ctxDistribution = document.getElementById('chartDistribution').getContext('2d');
            if (distributionChartInstance) distributionChartInstance.destroy();
            
            // Check if there is data, otherwise display default message
            const hasData = chartData.distribution.some(v => v > 0);
            
            distributionChartInstance = new Chart(ctxDistribution, {
                type: 'doughnut',
                data: {
                    labels: chartData.distribution_labels,
                    datasets: [{
                        data: hasData ? chartData.distribution : [1, 1, 1, 1, 1, 1, 1, 1], // placeholders if empty
                        backgroundColor: hasData ? [
                            '#e11d48', '#fb7185', '#2563eb', '#60a5fa', 
                            '#10b981', '#34d399', '#f59e0b', '#fbbf24'
                        ] : ['#e2e8f0','#e2e8f0','#e2e8f0','#e2e8f0','#e2e8f0','#e2e8f0','#e2e8f0','#e2e8f0'],
                        borderWidth: 2,
                        borderColor: '#ffffff'
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom', labels: { boxWidth: 10, font: { family: 'Poppins', size: 10 } } },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    if (!hasData) return 'No donation records';
                                    return `${context.label}: ${context.raw.toFixed(2)} Units`;
                                }
                            }
                        }
                    },
                    cutout: '65%'
                }
            });
        }

        function loadMiniTables() {
            // Load donations mini table
            fetch('index.php?api=get_donations')
                .then(res => res.json())
                .then(data => {
                    const tbody = document.getElementById('dashboard-donations-tbody');
                    tbody.innerHTML = '';
                    if (data.success && data.donations.length > 0) {
                        data.donations.slice(0, 5).forEach(row => {
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td><strong>${escapeHTML(row.donor_name)}</strong></td>
                                <td><span class="badge-blood">${row.blood_type}</span></td>
                                <td>${parseFloat(row.units).toFixed(2)} U</td>
                                <td>${row.donated_at}</td>
                            `;
                            tbody.appendChild(tr);
                        });
                    } else {
                        tbody.innerHTML = `<tr><td colspan="4" class="empty-row-text">No donation history</td></tr>`;
                    }
                });

            // Load requests mini table
            fetch('index.php?api=get_requests')
                .then(res => res.json())
                .then(data => {
                    const tbody = document.getElementById('dashboard-requests-tbody');
                    tbody.innerHTML = '';
                    if (data.success && data.requests.length > 0) {
                        data.requests.slice(0, 5).forEach(row => {
                            const isUrgent = parseInt(row.urgent) === 1;
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td><strong>${escapeHTML(row.patient_name)}</strong></td>
                                <td>
                                    <span class="badge-blood">${row.blood_type}</span>
                                    ${isUrgent ? '<span class="urgent-badge">Urgent</span>' : ''}
                                </td>
                                <td>${parseFloat(row.units_required).toFixed(2)} U</td>
                                <td><span class="status-badge ${row.status.toLowerCase()}">${row.status}</span></td>
                            `;
                            tbody.appendChild(tr);
                        });
                    } else {
                        tbody.innerHTML = `<tr><td colspan="4" class="empty-row-text">No requisitionslogged</td></tr>`;
                    }
                });
        }

        // --------------------------------------------------------
        // Inventory Actions
        // --------------------------------------------------------
        function fetchInventory() {
            return fetch('index.php?api=get_inventory')
                .then(res => res.json())
                .then(data => {
                    const tbody = document.getElementById('inventory-tbody');
                    tbody.innerHTML = '';
                    if (data.success && data.inventory.length > 0) {
                        data.inventory.forEach(row => {
                            const qty = parseFloat(row.units_available);
                            const isCritical = qty < 5.00;
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td><span class="badge-blood" style="font-size:1rem; padding: 6px 12px;">${row.blood_type}</span></td>
                                <td><strong>${qty.toFixed(2)} Units</strong></td>
                                <td>
                                    <span class="status-badge ${isCritical ? 'rejected' : 'approved'}">
                                        ${isCritical ? '<i class="ri-alert-fill"></i> Critical Stock' : '<i class="ri-checkbox-circle-fill"></i> Stable Stock'}
                                    </span>
                                </td>
                                <td>${row.updated_at}</td>
                                <td style="text-align: right;">
                                    <button class="btn-row-action edit-btn" onclick="openInventoryModal('${row.blood_type}', ${qty})" title="Edit stock">
                                        <i class="ri-pencil-line"></i>
                                    </button>
                                </td>
                            `;
                            tbody.appendChild(tr);
                        });
                    } else {
                        tbody.innerHTML = `<tr><td colspan="5" class="empty-row-text">No inventory config</td></tr>`;
                    }
                }).catch(() => showToast('Sync Fail', 'Inventory levels sync failed.', 'error'));
        }

        function openInventoryModal(bloodType, units) {
            document.getElementById('inv-blood-type').value = bloodType;
            document.getElementById('inv-units').value = units;
            openModal('inventory-modal');
        }

        function saveInventory(e) {
            e.preventDefault();
            const bt = document.getElementById('inv-blood-type').value;
            const units = document.getElementById('inv-units').value;

            const fd = new FormData();
            fd.append('blood_type', bt);
            fd.append('units_available', units);

            fetch('index.php?api=update_inventory', {
                method: 'POST',
                body: fd
            }).then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('Stock Modified', `Set ${bt} reserves to ${units} units.`, 'success');
                    closeModal('inventory-modal');
                    refreshActiveData();
                } else {
                    showToast('Update Fail', data.message, 'error');
                }
            }).catch(() => showToast('Error', 'Server connection failure.', 'error'));
        }

        // --------------------------------------------------------
        // Donors Actions
        // --------------------------------------------------------
        function fetchDonors() {
            const query = document.getElementById('donor-search-input').value;
            return fetch(`index.php?api=get_donors&search=${encodeURIComponent(query)}`)
                .then(res => res.json())
                .then(data => {
                    const tbody = document.getElementById('donors-tbody');
                    tbody.innerHTML = '';
                    if (data.success) {
                        allDonorsCache = data.donors; // Cache list
                        if (data.donors.length > 0) {
                            data.donors.forEach(row => {
                                const tr = document.createElement('tr');
                                tr.innerHTML = `
                                    <td><strong>${escapeHTML(row.name)}</strong></td>
                                    <td>${row.age} yrs / ${row.gender}</td>
                                    <td><span class="badge-blood">${row.blood_type}</span></td>
                                    <td>
                                        <div><i class="ri-phone-line"></i> ${escapeHTML(row.phone)}</div>
                                        <div style="font-size:0.8rem; color:var(--text-muted);"><i class="ri-mail-line"></i> ${escapeHTML(row.email)}</div>
                                    </td>
                                    <td><span style="font-size:0.85rem;">${escapeHTML(row.address)}</span></td>
                                    <td>${row.last_donation ? `<strong>${row.last_donation}</strong>` : '<em style="color:var(--text-muted)">Never</em>'}</td>
                                    <td style="text-align: right;">
                                        <button class="btn-row-action edit-btn" onclick="openDonorModal('edit', ${row.id})" title="Edit Profile">
                                            <i class="ri-pencil-line"></i>
                                        </button>
                                        <button class="btn-row-action delete-btn" onclick="deleteDonor(${row.id}, '${escapeJS(row.name)}')" title="Delete Donor">
                                            <i class="ri-delete-bin-line"></i>
                                        </button>
                                    </td>
                                `;
                                tbody.appendChild(tr);
                            });
                        } else {
                            tbody.innerHTML = `<tr><td colspan="7" class="empty-row-text">No donors match searching query.</td></tr>`;
                        }
                    }
                });
        }

        function openDonorModal(mode, id = null) {
            const form = document.getElementById('donor-form');
            form.reset();
            document.getElementById('donor-id').value = '';

            if (mode === 'add') {
                document.getElementById('donor-modal-title').innerText = 'Register New Donor';
            } else if (mode === 'edit' && id) {
                document.getElementById('donor-modal-title').innerText = 'Edit Donor Details';
                const d = allDonorsCache.find(item => item.id == id);
                if (d) {
                    document.getElementById('donor-id').value = d.id;
                    document.getElementById('donor-name').value = d.name;
                    document.getElementById('donor-age').value = d.age;
                    document.getElementById('donor-gender').value = d.gender;
                    document.getElementById('donor-blood-type').value = d.blood_type;
                    document.getElementById('donor-phone').value = d.phone;
                    document.getElementById('donor-email').value = d.email;
                    document.getElementById('donor-address').value = d.address;
                    document.getElementById('donor-last-donation').value = d.last_donation || '';
                }
            }
            openModal('donor-modal');
        }

        function saveDonor(e) {
            e.preventDefault();
            const id = document.getElementById('donor-id').value;
            const mode = id ? 'update_donor' : 'add_donor';
            
            const fd = new FormData();
            if (id) fd.append('id', id);
            fd.append('name', document.getElementById('donor-name').value);
            fd.append('age', document.getElementById('donor-age').value);
            fd.append('gender', document.getElementById('donor-gender').value);
            fd.append('blood_type', document.getElementById('donor-blood-type').value);
            fd.append('phone', document.getElementById('donor-phone').value);
            fd.append('email', document.getElementById('donor-email').value);
            fd.append('address', document.getElementById('donor-address').value);
            fd.append('last_donation', document.getElementById('donor-last-donation').value);

            fetch(`index.php?api=${mode}`, {
                method: 'POST',
                body: fd
            }).then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('Donor Registry', data.message, 'success');
                    closeModal('donor-modal');
                    refreshActiveData();
                } else {
                    showToast('Registry Error', data.message, 'error');
                }
            });
        }

        function deleteDonor(id, name) {
            if (confirm(`Are you absolutely sure you want to delete donor "${name}"? All associated donation records will be cascade deleted.`)) {
                const fd = new FormData();
                fd.append('id', id);
                fetch('index.php?api=delete_donor', {
                    method: 'POST',
                    body: fd
                }).then(res => res.json())
                .then(data => {
                    if (data.success) {
                        showToast('Record Deleted', data.message, 'success');
                        refreshActiveData();
                    } else {
                        showToast('Deletion Fail', data.message, 'error');
                    }
                });
            }
        }

        // --------------------------------------------------------
        // Patients Actions
        // --------------------------------------------------------
        function fetchPatients() {
            const query = document.getElementById('patient-search-input').value;
            return fetch(`index.php?api=get_patients&search=${encodeURIComponent(query)}`)
                .then(res => res.json())
                .then(data => {
                    const tbody = document.getElementById('patients-tbody');
                    tbody.innerHTML = '';
                    if (data.success) {
                        allPatientsCache = data.patients; // Cache list
                        if (data.patients.length > 0) {
                            data.patients.forEach(row => {
                                const tr = document.createElement('tr');
                                tr.innerHTML = `
                                    <td><strong>${escapeHTML(row.name)}</strong></td>
                                    <td>${row.age} yrs / ${row.gender}</td>
                                    <td><span class="badge-blood">${row.blood_type}</span></td>
                                    <td><i class="ri-phone-line"></i> ${escapeHTML(row.phone)}</td>
                                    <td><span class="urgent-badge" style="background-color: var(--accent-light); color: var(--accent);">${escapeHTML(row.disease)}</span></td>
                                    <td><span style="font-size:0.85rem;">${escapeHTML(row.address)}</span></td>
                                    <td style="text-align: right;">
                                        <button class="btn-row-action edit-btn" onclick="openPatientModal('edit', ${row.id})" title="Edit Details">
                                            <i class="ri-pencil-line"></i>
                                        </button>
                                        <button class="btn-row-action delete-btn" onclick="deletePatient(${row.id}, '${escapeJS(row.name)}')" title="Delete Patient">
                                            <i class="ri-delete-bin-line"></i>
                                        </button>
                                    </td>
                                `;
                                tbody.appendChild(tr);
                            });
                        } else {
                            tbody.innerHTML = `<tr><td colspan="7" class="empty-row-text">No patients matched.</td></tr>`;
                        }
                    }
                });
        }

        function openPatientModal(mode, id = null) {
            const form = document.getElementById('patient-form');
            form.reset();
            document.getElementById('patient-id').value = '';

            if (mode === 'add') {
                document.getElementById('patient-modal-title').innerText = 'Register Patient';
            } else if (mode === 'edit' && id) {
                document.getElementById('patient-modal-title').innerText = 'Modify Patient Profile';
                const p = allPatientsCache.find(item => item.id == id);
                if (p) {
                    document.getElementById('patient-id').value = p.id;
                    document.getElementById('patient-name').value = p.name;
                    document.getElementById('patient-age').value = p.age;
                    document.getElementById('patient-gender').value = p.gender;
                    document.getElementById('patient-blood-type').value = p.blood_type;
                    document.getElementById('patient-phone').value = p.phone;
                    document.getElementById('patient-disease').value = p.disease;
                    document.getElementById('patient-address').value = p.address;
                }
            }
            openModal('patient-modal');
        }

        function savePatient(e) {
            e.preventDefault();
            const id = document.getElementById('patient-id').value;
            const mode = id ? 'update_patient' : 'add_patient';

            const fd = new FormData();
            if (id) fd.append('id', id);
            fd.append('name', document.getElementById('patient-name').value);
            fd.append('age', document.getElementById('patient-age').value);
            fd.append('gender', document.getElementById('patient-gender').value);
            fd.append('blood_type', document.getElementById('patient-blood-type').value);
            fd.append('phone', document.getElementById('patient-phone').value);
            fd.append('disease', document.getElementById('patient-disease').value);
            fd.append('address', document.getElementById('patient-address').value);

            fetch(`index.php?api=${mode}`, {
                method: 'POST',
                body: fd
            }).then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('Patient Registry', data.message, 'success');
                    closeModal('patient-modal');
                    refreshActiveData();
                } else {
                    showToast('Patient Saved Failed', data.message, 'error');
                }
            });
        }

        function deletePatient(id, name) {
            if (confirm(`Are you absolutely sure you want to delete patient "${name}"? All associated requisitions will be cascade deleted.`)) {
                const fd = new FormData();
                fd.append('id', id);
                fetch('index.php?api=delete_patient', {
                    method: 'POST',
                    body: fd
                }).then(res => res.json())
                .then(data => {
                    if (data.success) {
                        showToast('Record Deleted', data.message, 'success');
                        refreshActiveData();
                    } else {
                        showToast('Deletion Fail', data.message, 'error');
                    }
                });
            }
        }

        // --------------------------------------------------------
        // Donations Actions
        // --------------------------------------------------------
        function fetchDonations() {
            return fetch('index.php?api=get_donations')
                .then(res => res.json())
                .then(data => {
                    const tbody = document.getElementById('donations-tbody');
                    tbody.innerHTML = '';
                    if (data.success && data.donations.length > 0) {
                        data.donations.forEach(row => {
                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td><strong>${escapeHTML(row.donor_name)}</strong></td>
                                <td><span class="badge-blood">${row.blood_type}</span></td>
                                <td><strong>${parseFloat(row.units).toFixed(2)} Units</strong></td>
                                <td>${row.donated_at}</td>
                                <td><span style="font-size:0.85rem; color: var(--text-muted);">${escapeHTML(row.notes || '-')}</span></td>
                            `;
                            tbody.appendChild(tr);
                        });
                    } else {
                        tbody.innerHTML = `<tr><td colspan="5" class="empty-row-text">No donation transactions found.</td></tr>`;
                    }
                });
        }

        function openDonationModal() {
            // First fetch the list of donors to fill selection dropdown
            fetch('index.php?api=get_donors')
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        const select = document.getElementById('don-donor-id');
                        select.innerHTML = '<option value="">Choose Donor...</option>';
                        data.donors.forEach(donor => {
                            const opt = document.createElement('option');
                            opt.value = donor.id;
                            opt.setAttribute('data-bloodtype', donor.blood_type);
                            opt.innerText = `${donor.name} (${donor.blood_type})`;
                            select.appendChild(opt);
                        });

                        document.getElementById('donation-form').reset();
                        document.getElementById('don-blood-type').value = '';
                        document.getElementById('don-date').valueAsDate = new Date();
                        openModal('donation-modal');
                    } else {
                        showToast('Error', 'Failed to retrieve donors list.', 'error');
                    }
                });
        }

        function handleDonorSelectionChange() {
            const select = document.getElementById('don-donor-id');
            const selectedOpt = select.options[select.selectedIndex];
            const bloodTypeField = document.getElementById('don-blood-type');

            if (selectedOpt && selectedOpt.value) {
                bloodTypeField.value = selectedOpt.getAttribute('data-bloodtype');
            } else {
                bloodTypeField.value = '';
            }
        }

        function saveDonation(e) {
            e.preventDefault();
            const donorId = document.getElementById('don-donor-id').value;
            const bloodType = document.getElementById('don-blood-type').value;
            const units = document.getElementById('don-units').value;
            const date = document.getElementById('don-date').value;
            const notes = document.getElementById('don-notes').value;

            const fd = new FormData();
            fd.append('donor_id', donorId);
            fd.append('blood_type', bloodType);
            fd.append('units', units);
            fd.append('donated_at', date);
            fd.append('notes', notes);

            fetch('index.php?api=add_donation', {
                method: 'POST',
                body: fd
            }).then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('Donation Saved', data.message, 'success');
                    closeModal('donation-modal');
                    refreshActiveData();
                } else {
                    showToast('Transaction Failure', data.message, 'error');
                }
            });
        }

        // --------------------------------------------------------
        // Requisitions / Requests Actions
        // --------------------------------------------------------
        function fetchRequests() {
            return fetch('index.php?api=get_requests')
                .then(res => res.json())
                .then(data => {
                    const tbody = document.getElementById('requests-tbody');
                    tbody.innerHTML = '';
                    if (data.success && data.requests.length > 0) {
                        data.requests.forEach(row => {
                            const isPending = row.status === 'Pending';
                            const isUrgent = parseInt(row.urgent) === 1;
                            
                            let controls = '';
                            if (isPending) {
                                controls = `
                                    <button class="btn-row-action approve-btn" onclick="approveRequest(${row.id})" title="Approve Request">
                                        <i class="ri-checkbox-circle-line"></i>
                                    </button>
                                    <button class="btn-row-action reject-btn" onclick="rejectRequest(${row.id})" title="Reject Request">
                                        <i class="ri-close-circle-line"></i>
                                    </button>
                                `;
                            } else {
                                controls = `<span style="font-size:0.8rem; color:var(--text-muted)">Completed</span>`;
                            }

                            const tr = document.createElement('tr');
                            tr.innerHTML = `
                                <td><strong>${escapeHTML(row.patient_name)}</strong></td>
                                <td>
                                    <span class="badge-blood">${row.blood_type}</span>
                                    ${isUrgent ? '<span class="urgent-badge">Urgent</span>' : ''}
                                </td>
                                <td><strong>${parseFloat(row.units_required).toFixed(2)} Units</strong></td>
                                <td><span class="status-badge ${row.status.toLowerCase()}">${row.status}</span></td>
                                <td><span style="font-size:0.8rem; color:var(--text-muted);">${row.created_at}</span></td>
                                <td>${row.approved_at ? `<span style="font-size:0.8rem;">${row.approved_at}</span>` : '<em style="color:var(--text-muted)">-</em>'}</td>
                                <td style="text-align: right;">${controls}</td>
                            `;
                            tbody.appendChild(tr);
                        });
                    } else {
                        tbody.innerHTML = `<tr><td colspan="7" class="empty-row-text">No blood requisitions logged.</td></tr>`;
                    }
                });
        }

        function openRequestModal() {
            fetch('index.php?api=get_patients')
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        const select = document.getElementById('req-patient-id');
                        select.innerHTML = '<option value="">Choose Patient...</option>';
                        data.patients.forEach(patient => {
                            const opt = document.createElement('option');
                            opt.value = patient.id;
                            opt.setAttribute('data-bloodtype', patient.blood_type);
                            opt.innerText = `${patient.name} (${patient.blood_type})`;
                            select.appendChild(opt);
                        });

                        document.getElementById('request-form').reset();
                        document.getElementById('req-blood-type').value = '';
                        openModal('request-modal');
                    } else {
                        showToast('Error', 'Failed to retrieve patients list.', 'error');
                    }
                });
        }

        function handlePatientSelectionChange() {
            const select = document.getElementById('req-patient-id');
            const selectedOpt = select.options[select.selectedIndex];
            const bloodTypeField = document.getElementById('req-blood-type');

            if (selectedOpt && selectedOpt.value) {
                bloodTypeField.value = selectedOpt.getAttribute('data-bloodtype');
            } else {
                bloodTypeField.value = '';
            }
        }

        function saveRequest(e) {
            e.preventDefault();
            const patientId = document.getElementById('req-patient-id').value;
            const bloodType = document.getElementById('req-blood-type').value;
            const units = document.getElementById('req-units').value;
            const urgent = document.getElementById('req-urgent').checked;
            const notes = document.getElementById('req-notes').value;

            const fd = new FormData();
            fd.append('patient_id', patientId);
            fd.append('blood_type', bloodType);
            fd.append('units_required', units);
            if (urgent) fd.append('urgent', '1');
            fd.append('notes', notes);

            fetch('index.php?api=add_request', {
                method: 'POST',
                body: fd
            }).then(res => res.json())
            .then(data => {
                if (data.success) {
                    showToast('Request Logged', data.message, 'success');
                    closeModal('request-modal');
                    refreshActiveData();
                } else {
                    showToast('Failed to Save', data.message, 'error');
                }
            });
        }

        function approveRequest(id) {
            if (confirm("Confirm requisition approval? Stock matching the request will be automatically deducted from inventory.")) {
                const fd = new FormData();
                fd.append('id', id);
                fetch('index.php?api=approve_request', {
                    method: 'POST',
                    body: fd
                }).then(res => res.json())
                .then(data => {
                    if (data.success) {
                        showToast('Approved', data.message, 'success');
                        refreshActiveData();
                    } else {
                        showToast('Approval Rejected', data.message, 'error');
                    }
                });
            }
        }

        function rejectRequest(id) {
            if (confirm("Are you sure you want to reject this request?")) {
                const fd = new FormData();
                fd.append('id', id);
                fetch('index.php?api=reject_request', {
                    method: 'POST',
                    body: fd
                }).then(res => res.json())
                .then(data => {
                    if (data.success) {
                        showToast('Rejected', data.message, 'success');
                        refreshActiveData();
                    } else {
                        showToast('Rejection Failure', data.message, 'error');
                    }
                });
            }
        }

        // --------------------------------------------------------
        // Helper Utilities
        // --------------------------------------------------------
        function openModal(id) {
            document.getElementById(id).classList.add('active');
        }

        function closeModal(id) {
            document.getElementById(id).classList.remove('active');
        }

        function escapeHTML(str) {
            if (!str) return '';
            return str.replace(/&/g, '&amp;')
                      .replace(/</g, '&lt;')
                      .replace(/>/g, '&gt;')
                      .replace(/"/g, '&quot;')
                      .replace(/'/g, '&#039;');
        }

        function escapeJS(str) {
            if (!str) return '';
            return str.replace(/\\/g, '\\\\')
                      .replace(/'/g, "\\'")
                      .replace(/"/g, '\\"')
                      .replace(/\n/g, '\\n')
                      .replace(/\r/g, '\\r');
        }
    </script>
</body>
</html>
<?php endif; ?>
