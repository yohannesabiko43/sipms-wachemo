<?php
require_once __DIR__ . '/helpers.php';

// PUT YOUR REAL GMAIL HERE
$to = "YOUR_REAL_GMAIL@gmail.com"; 
$subject = "SIPMS Final Email Test";
$body = "<h1>It works!</h1><p>If you see this, the native mailer is working.</p>";

echo "Attempting to send email to: " . $to . "<br>";

if (sipms_send_email($to, "Test User", $subject, $body)) {
    echo "<h3 style='color:green;'>The server accepted the email. Go check your Gmail inbox AND Spam folder.</h3>";
} else {
    echo "<h3 style='color:red;'>The server failed to send. ByetHost might be blocking the mail() function.</h3>";
}
?>