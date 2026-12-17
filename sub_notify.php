<?php

# Subscription callbacks still run in maintenance mode (app/config.php kill-switch)
define('ALLOW_MAINTENANCE_RUN', true);

require_once __DIR__ . "/app/logger.php";
require_once __DIR__ . "/app/config.php";

$_ENV['PLATFORM'] === 'bdapps' ? require_once __DIR__ . "/app/msg_en.php" : require_once __DIR__ . "/app/msg_sl.php";
require_once __DIR__ . "/app/telco.php";

$jsonRequest = json_decode(file_get_contents('php://input'), true);
if (isset(
    $jsonRequest['applicationId'],
    $jsonRequest['status'],
    $jsonRequest['subscriberId'],
    $jsonRequest['timeStamp']
)) {
    dashlog('Subscription Notification: ' . var_dump_ret($jsonRequest));
    if ($jsonRequest['applicationId'] === app['app_id']) {
        $regex_api_timestamp = "/(?<year>^\d{4})(?<month>\d{2})(?<day>\d{2})/";
        preg_match($regex_api_timestamp, $jsonRequest['timeStamp'], $date);

        $date = $date['year'] . "-" . $date['month'] . "-" . $date['day'];
        $address = "tel:" . $jsonRequest['subscriberId'];
        $sub_status = $jsonRequest['status'];

        $sql = "Select address, username from " . app['user_table'] . " WHERE address= ?";
        $user = getSQLdata($mysqli, $sql, [$address]);

        # bdapps masked number change update
        if ($_ENV['PLATFORM'] === 'bdapps' && $sub_status === app['sub_unreg']) {
            updateUserDB($mysqli, $address, ['name' => null, 'username' => null, 'birthdate' => null]);
        }

        if ($user && isset($user['address'])) {
            updateUserDB($mysqli, $address, ['sub_status' => $sub_status, 'sub_date' => $date]);
        } else {
            $sql = "INSERT INTO " . app['user_table'] . " (address, sub_status, sub_date) VALUES (?, ?, ?)";
            executeSQL($mysqli, $sql, [$address, $sub_status, $date]);
        }

        if ($sub_status !== app['sub_unreg']) {
            $user_username = ($user && isset($user['username'])) ? $user['username'] : '';
            if (empty($user_username)) {
                for ($i=0; $i < 10 ; $i++) { 
                    $username = mt_rand(10000, 99999);
                    $sql = "UPDATE " . app['user_table'] . " SET username = ? WHERE address= ?";
    
                    if ($mysqli->execute_query($sql, [$username, $address])) {
                        dblog("Success: " . $sql);
                        break;
                    } else {
                        dblog("Error: " . $mysqli->error . "\n" . $sql);
                    }
                }
            }
            else {
                $username = $user_username;
            }

            # No username SMS while the app is closed
            if (!filter_var($_ENV['APP_MAINTENANCE'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $sender = new SMSSender(app['sms_url'], app['app_id'], app['password']);
                $message = msg['username_info'] . $username . "\n" . msg['help_chat'];
                smslog("Message\n" . $message);
                $sender->sms($message, $address);
            }
        }
    }
}
