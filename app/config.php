<?php

require_once dirname(__DIR__) . "/vendor/autoload.php";
require_once __DIR__ . "/logger.php";

$dotenv = Dotenv\Dotenv::createImmutable(dirname(__DIR__));
$dotenv->load();

# Maintenance Mode (Global 500 error switch with CLI bypass support)
if (isset($_ENV['APP_MAINTENANCE']) && filter_var($_ENV['APP_MAINTENANCE'], FILTER_VALIDATE_BOOLEAN)) {
    if (!defined('ALLOW_MAINTENANCE_RUN') || !ALLOW_MAINTENANCE_RUN) {
        if (php_sapi_name() === 'cli') {
            fwrite(STDERR, "500 Internal Server Error\n");
        } else {
            http_response_code(500);
            header("Content-Type: text/plain; charset=UTF-8");
            echo "500 Internal Server Error";
        }
        exit(1);
    }
}

# Application Constants
$app_arr = array(
    # USSD Operations
    'mo_init' => "mo-init",
    'mt_cont' => "mt-cont",
    'mt_fin' => "mt-fin",

    # Subscription Keyword
    'sub_reg' => "REGISTERED",
    'sub_unreg' => "UNREGISTERED",
    'sub_pending' => "PENDING CHARGE",
    'sub_not_confirmed' => "PENDING CONFIRMATION",

    # API URLs
    'ussd_url' => $_ENV['USSD_URL'] ?: 'http://127.0.0.1:7000/ussd/send',
    'sms_url' => $_ENV['SMS_URL'] ?: 'http://127.0.0.1:7000/sms/send',
    'sub_msg_url' => $_ENV['SUB_MSG_URL'] ?: 'http://127.0.0.1:7000/subscription/send',
    'sub_base_url' => $_ENV['SUB_BASE_URL'] ?: 'http://127.0.0.1:7000/subscription/query-base',
    'sub_status_url' => $_ENV['SUB_STATUS_URL'] ?: 'http://127.0.0.1:7000/subscription/getStatus',
    'sub_list_url' => (isset($_ENV['SUB_LIST_URL']) && $_ENV['SUB_LIST_URL'] !== '') ? $_ENV['SUB_LIST_URL'] : 'https://api.mspace.lk/subscription/getSubscriberList',
    'sub_charging_info_url' => (isset($_ENV['SUB_CHARGING_INFO_URL']) && $_ENV['SUB_CHARGING_INFO_URL'] !== '') ? $_ENV['SUB_CHARGING_INFO_URL'] : 'https://api.mspace.lk/subscription/getSubscriberChargingInfo',
    'otp_request_url' => $_ENV['OTP_REQUEST_URL'] ?: '',
    'otp_verify_url' => $_ENV['OTP_VERIFY_URL'] ?: '',

    # App Configurations
    'platform' => $_ENV['PLATFORM'] ?: 'ideamart',
    'reg_action' => '1',
    'version' => '1.0',
    'app_id' => $_ENV['APP_ID'] ?: 'APP_000001', 
    'password' => $_ENV['PASSWORD'] ?: 'password',
    'app_name' => $_ENV['APP_NAME'] ?: 'Telco',
    'keyword' => $_ENV['KEYWORD'] ?: 'tel', 
    'ussd' => $_ENV['USSD'] ?: '*213*99#',
    'sms' => $_ENV['SMS'] ?: '21213',
    'sms_reg' => $_ENV['PLATFORM'] === 'bdapps' ? 'START' : 'REG',
    'sms_unreg' => $_ENV['PLATFORM'] === 'mspace' ? 'DREG' : 'UNREG',

    # DB Configurations
    'db_url' => $_ENV['DB_URL'] ?: 'localhost',
    'db_user' => $_ENV['DB_USER'] ?: 'root', 
    'db_password' => $_ENV['DB_PASSWORD'] ?: '',
    'db_name' => $_ENV['DB_NAME'] ?: 'telco', 
    'state_table' => $_ENV['MAIN_TABLE'] ?: 'telco_state', 
    'user_table' => $_ENV['USER_TABLE'] ?: 'telco_users',
    'dash_table' => $_ENV['DASH_TABLE'] ?: 'telco_dashboard',
    'search_table' => $_ENV['SEARCH_TABLE'] ?: 'telco_search',

    # Dashboard Auth
    'dash_user' => (isset($_ENV['DASHBOARD_USERNAME']) && $_ENV['DASHBOARD_USERNAME'] !== '') ? $_ENV['DASHBOARD_USERNAME'] : 'admin',
    'dash_pass' => (isset($_ENV['DASHBOARD_PASSWORD']) && $_ENV['DASHBOARD_PASSWORD'] !== '') ? $_ENV['DASHBOARD_PASSWORD'] : 'admin'
);

# Case insesitive constants are deprecated notice
define("app", $app_arr);

// Create connection
$mysqli = new mysqli(app['db_url'], app['db_user'], app['db_password'], app['db_name']);

// Check connection
if ($mysqli->connect_error) {
  dblog("Connection failed: " . $mysqli->connect_error);
}
dblog($mysqli->host_info);

// Not throwing an exception in exec and get sql creates wrong output
// but my old code use this as a feature
// I need to rewrite them
// Without try ... catch block, internal server error when an exception is thrown

# $params given: run as a prepared statement (values bound, never parsed as SQL). PHP 8.2+.
function executeSQL($mysqli, $sql, $params = null) {
    if ($params !== null) {
        if ($mysqli->execute_query($sql, $params)) {
            dblog("Success: " . $sql . "\n" . var_dump_ret($params));
        } else {
            dblog("Error: " . $mysqli->error . "\n" . $sql);
        }
        return;
    }
    $isMulti = strpos($sql, ';', strpos($sql, ';')) !== false;
    if ($isMulti) {
        if ($mysqli->multi_query($sql)) {
            dblog("Success: " . $sql);
        } else {
            dblog("Error: " . $mysqli->error . "\n" . $sql);
        }
    } elseif ($mysqli->query($sql)) {
        dblog("Success: " . $sql);
    } else {
        dblog("Error: " . $mysqli->error . "\n" . $sql);
    }
}

function getSQLdata($mysqli, $sql, $params = null) {
    $result = $params === null ? $mysqli->query($sql) : $mysqli->execute_query($sql, $params);

    if ($result->num_rows > 0) {
        // multiple rows
        if ($result->num_rows > 1) {
            $rows = array();
            // multi-dimensional arrays
            while($row = $result->fetch_assoc()) {
                $rows[] = $row;
            }
            dblog("Success: ".$sql."\n".var_dump_ret($rows));
            $result->close();
            return $rows;
        } else {
            $row = $result->fetch_assoc();
            $result->close();
            dblog("Success: ".$sql."\n".var_dump_ret($row));
            return $row;
        }
        
    } else {
        dblog("Error: " . $mysqli->error . "\n" . $sql);
    }
    return false;
}

# Column names come from code; every value (and the WHERE key) is bound.
function updateDB($mysqli, $table, $whereCol, $whereVal, $data) {
    $sets = [];
    foreach (array_keys($data) as $key) {
        $sets[] = "$key = ?";
    }
    $params = array_values($data);
    $params[] = $whereVal;
    executeSQL($mysqli, "UPDATE $table SET " . implode(', ', $sets) . " WHERE $whereCol = ?", $params);
}

function updateUserDB($mysqli, $address, $data) {
    updateDB($mysqli, app['user_table'], 'address', $address, $data);
}

function updateSearchDB($mysqli, $address, $data) {
    updateDB($mysqli, app['search_table'], 'address', $address, $data);
}

function updateStateDB($mysqli, $address, $stage, $flow = false) {
    $data = ['stage' => $stage];
    if ($flow) {
        $data['flow'] = $flow;
    }
    updateDB($mysqli, app['state_table'], 'address', $address, $data);
}

function updateDashDB($mysqli, $date, $data) {
    updateDB($mysqli, app['dash_table'], 'date', $date, $data);
}

function addOTPUsers($mysqli, $address, $sub_status) {
    $sql = "Select * from ". app['user_table'] ." WHERE address = ?";
    $user = getSQLdata($mysqli, $sql, [$address]);
    $date = date("Y-m-d");

    if(!$user) {
        $sql = "INSERT INTO ". app['user_table'] ." (address, sub_status, sub_date) VALUES (?, ?, ?)";
        executeSQL($mysqli, $sql, [$address, $sub_status, $date]);
    }

    # If the user has a complete profile but sub_status is different from current
    if (isset($user['sub_status']) && $user['sub_status'] !== $sub_status) {
        updateUserDB($mysqli, $address, ['sub_status' => $sub_status, 'sub_date' => $date]);
    }

    // Without error handling, the output is wrong
    if ($mysqli->error) {
        return 'failed';
    }
    return 'success';
}

?>