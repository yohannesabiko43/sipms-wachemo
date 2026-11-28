<?php
require_once __DIR__ . '/helpers.php';

// Put YOUR personal email here to receive the test message
$my_test_email = "yohannesmood6@gmail.com"; 

echo "Attempting to send email...<br>";

$subject = "SIPMS Test Email";
$body = "<h2>It Works!</h2><p>This is a test email from the SIPMS system to prove the connection is secure and working.</p>";

if (send_system_email($my_test_email, "Test User", $subject, $body)) {
    echo "<h3 style='color:green;'>SUCCESS: Email sent successfully! Check your inbox.</h3>";
} else {
    echo "<h3 style='color:red;'>FAILED: Could not send email. Check your App Password or internet connection.</h3>";
}
?>