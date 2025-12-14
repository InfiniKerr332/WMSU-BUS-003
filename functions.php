<?php
require_once 'config.php';
require_once 'database.php';

/**
 * ✅ FIXED: Get logged in user data with GUARANTEED name
 * This will ALWAYS return a name, even if database column is NULL
 */
function get_logged_user() {
    if (!is_logged_in()) {
        return null;
    }
    
    $db = new Database();
    $conn = $db->connect();
    
    $stmt = $conn->prepare("SELECT * FROM users WHERE id = :id");
    $stmt->bindParam(':id', $_SESSION['user_id']);
    $stmt->execute();
    
    $user = $stmt->fetch();
    
    if (!$user) {
        return null;
    }
    
    // ✅ CRITICAL FIX: If name is empty/NULL, generate it NOW
    if (empty($user['name']) || trim($user['name']) === '') {
        // Build name from parts
        $name_parts = array_filter([
            $user['first_name'] ?? '',
            $user['middle_name'] ?? '',
            $user['last_name'] ?? ''
        ], function($part) {
            return !empty(trim($part));
        });
        
        $user['name'] = implode(' ', $name_parts);
        
        // Try to save it to database for next time
        try {
            $update_stmt = $conn->prepare("UPDATE users SET name = :name WHERE id = :id");
            $update_stmt->execute([
                ':name' => $user['name'],
                ':id' => $user['id']
            ]);
        } catch (Exception $e) {
            // Silently fail - name will still work in current session
            error_log("Could not update user name: " . $e->getMessage());
        }
    }
    
    // ✅ GUARANTEE: Name will never be empty
    if (empty($user['name'])) {
        $user['name'] = 'User';
    }
    
    return $user;
}

/**
 * Format full name from components
 */
function format_full_name($first_name, $middle_name, $last_name) {
    $parts = array_filter([
        trim($first_name ?? ''),
        trim($middle_name ?? ''),
        trim($last_name ?? '')
    ], function($part) {
        return !empty($part);
    });
    
    return implode(' ', $parts) ?: 'User';
}

/**
 * Get first name only (for greetings)
 */
function get_first_name($name_or_first_name) {
    if (empty($name_or_first_name)) {
        return 'User';
    }
    
    $parts = explode(' ', trim($name_or_first_name));
    return $parts[0];
}

/**
 * Parse full name into components (for forms)
 */
function parse_full_name($full_name) {
    $parts = array_values(array_filter(explode(' ', trim($full_name ?? ''))));
    $count = count($parts);
    
    if ($count === 0) {
        return ['first_name' => '', 'middle_name' => null, 'last_name' => ''];
    } elseif ($count === 1) {
        return ['first_name' => $parts[0], 'middle_name' => null, 'last_name' => ''];
    } elseif ($count === 2) {
        return ['first_name' => $parts[0], 'middle_name' => null, 'last_name' => $parts[1]];
    } else {
        return [
            'first_name' => $parts[0],
            'middle_name' => implode(' ', array_slice($parts, 1, $count - 2)),
            'last_name' => $parts[$count - 1]
        ];
    }
}

/**
 * Get user by ID with name fallback
 */
function get_user_by_id($user_id) {
    $db = new Database();
    $conn = $db->connect();
    
    $stmt = $conn->prepare("SELECT * FROM users WHERE id = :id");
    $stmt->bindParam(':id', $user_id);
    $stmt->execute();
    
    $user = $stmt->fetch();
    
    if (!$user) {
        return null;
    }
    
    // ✅ Generate name if missing
    if (empty($user['name']) || trim($user['name']) === '') {
        $user['name'] = format_full_name(
            $user['first_name'] ?? '', 
            $user['middle_name'] ?? '', 
            $user['last_name'] ?? ''
        );
    }
    
    return $user;
}

// ==========================================
// PASSWORD FUNCTIONS
// ==========================================

function hash_password($password) {
    return password_hash($password, PASSWORD_DEFAULT);
}

function verify_password($password, $hash) {
    return password_verify($password, $hash);
}

function validate_password($password) {
    $errors = [];
    
    if (strlen($password) < MIN_PASSWORD_LENGTH) {
        $errors[] = 'Password must be at least ' . MIN_PASSWORD_LENGTH . ' characters long';
    }
    
    if (!preg_match('/[A-Z]/', $password)) {
        $errors[] = 'Password must contain at least one uppercase letter';
    }
    
    if (!preg_match('/[!@#$%^&*(),.?":{}|<>]/', $password)) {
        $errors[] = 'Password must contain at least one special character';
    }
    
    return $errors;
}

// ==========================================
// INPUT VALIDATION & SANITIZATION
// ==========================================

function clean_input($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data);
    return $data;
}

function validate_email($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

// ==========================================
// DATE & TIME FUNCTIONS
// ==========================================

function format_date($date) {
    return date('F d, Y', strtotime($date));
}

function format_time($time) {
    return date('g:i A', strtotime($time));
}

function is_sunday($date) {
    return date('w', strtotime($date)) == 0;
}

function is_past_date($date) {
    return strtotime($date) < strtotime(date('Y-m-d'));
}

function is_working_day($date) {
    $day_of_week = date('N', strtotime($date));
    return $day_of_week < 7;
}

function get_approval_deadline($reservation_date, $reservation_time) {
    $reservation_datetime = strtotime($reservation_date . ' ' . $reservation_time);
    $deadline = $reservation_datetime - (24 * 60 * 60);
    
    if (date('N', $deadline) == 7) {
        $deadline = strtotime('last Saturday', $deadline);
        $deadline = strtotime('17:00:00', $deadline);
    }
    
    return date('Y-m-d H:i:s', $deadline);
}

function can_approve_reservation($reservation_date, $reservation_time) {
    $now = time();
    $reservation_datetime = strtotime($reservation_date . ' ' . $reservation_time);
    $time_difference = $reservation_datetime - $now;
    
    return $time_difference >= (24 * 60 * 60);
}

function is_within_approval_deadline($reservation_date) {
    $now = new DateTime();
    $res_date = new DateTime($reservation_date);
    
    $interval = $now->diff($res_date);
    $hours_diff = ($interval->days * 24) + $interval->h;
    
    return $hours_diff >= 24;
}

// ==========================================
// BUS & DRIVER AVAILABILITY
// ==========================================

function is_date_available($date, $exclude_reservation_id = null) {
    $db = new Database();
    $conn = $db->connect();
    
    $sql = "SELECT COUNT(*) as count FROM reservations 
            WHERE reservation_date = :date 
            AND status IN ('pending', 'approved')";
    
    if ($exclude_reservation_id) {
        $sql .= " AND id != :exclude_id";
    }
    
    $stmt = $conn->prepare($sql);
    $stmt->bindParam(':date', $date);
    
    if ($exclude_reservation_id) {
        $stmt->bindParam(':exclude_id', $exclude_reservation_id);
    }
    
    $stmt->execute();
    $result = $stmt->fetch();
    
    return $result['count'] < 3;
}

function get_available_buses($date, $exclude_reservation_id = null) {
    $db = new Database();
    $conn = $db->connect();
    
    $sql = "SELECT b.* FROM buses b 
            WHERE b.status = 'available' 
            AND (b.deleted = 0 OR b.deleted IS NULL)
            AND b.id NOT IN (
                SELECT bus_id FROM reservations 
                WHERE reservation_date = :date 
                AND status IN ('pending', 'approved')
                AND bus_id IS NOT NULL";
    
    if ($exclude_reservation_id) {
        $sql .= " AND id != :exclude_id";
    }
    
    $sql .= ")";
    
    $stmt = $conn->prepare($sql);
    $stmt->bindParam(':date', $date);
    
    if ($exclude_reservation_id) {
        $stmt->bindParam(':exclude_id', $exclude_reservation_id);
    }
    
    $stmt->execute();
    return $stmt->fetchAll();
}

function get_available_drivers($date, $exclude_reservation_id = null) {
    $db = new Database();
    $conn = $db->connect();
    
    $sql = "SELECT d.* FROM drivers d 
            WHERE d.status = 'available' 
            AND (d.deleted = 0 OR d.deleted IS NULL)
            AND d.id NOT IN (
                SELECT driver_id FROM reservations 
                WHERE reservation_date = :date 
                AND status IN ('pending', 'approved')
                AND driver_id IS NOT NULL";
    
    if ($exclude_reservation_id) {
        $sql .= " AND id != :exclude_id";
    }
    
    $sql .= ")";
    
    $stmt = $conn->prepare($sql);
    $stmt->bindParam(':date', $date);
    
    if ($exclude_reservation_id) {
        $stmt->bindParam(':exclude_id', $exclude_reservation_id);
    }
    
    $stmt->execute();
    return $stmt->fetchAll();
}

// ==========================================
// DISPLAY & UI FUNCTIONS
// ==========================================

function get_status_badge($status) {
    $badges = array(
        'pending' => '<span class="badge badge-pending">Pending</span>',
        'approved' => '<span class="badge badge-approved">Approved</span>',
        'rejected' => '<span class="badge badge-rejected">Rejected</span>',
        'cancelled' => '<span class="badge badge-cancelled">Cancelled</span>'
    );
    
    return isset($badges[$status]) ? $badges[$status] : '<span class="badge">' . htmlspecialchars($status) . '</span>';
}

function get_role_name($role) {
    $roles = array(
        'student' => 'Student',
        'employee' => 'Employee',
        'teacher' => 'Teacher',
        'admin' => 'Administrator'
    );
    return isset($roles[$role]) ? $roles[$role] : 'Unknown';
}

function generate_reservation_code($id) {
    return 'WMSU-' . str_pad($id, 6, '0', STR_PAD_LEFT);
}

// ==========================================
// NAVIGATION & REDIRECT
// ==========================================

function redirect($url) {
    header("Location: " . $url);
    exit();
}

function set_message($type, $message) {
    $_SESSION['alert_type'] = $type;
    $_SESSION['alert_message'] = $message;
}

function get_message() {
    if (isset($_SESSION['alert_message'])) {
        $type = $_SESSION['alert_type'];
        $message = $_SESSION['alert_message'];
        unset($_SESSION['alert_type']);
        unset($_SESSION['alert_message']);
        return array('type' => $type, 'message' => $message);
    }
    return null;
}

// ==========================================
// EMAIL & NOTIFICATIONS
// ==========================================

require_once __DIR__ . '/email_config.php';
require_once __DIR__ . '/notifications.php';
?>