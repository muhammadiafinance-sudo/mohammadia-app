<?php
/* Copy this file to config.php (same folder) and fill in your Hostinger database.
   hPanel → Databases → MySQL Databases: create a database and a user, then copy the names here.
   The host is usually "localhost" on Hostinger shared hosting. */
const DB_HOST = 'localhost';
const DB_NAME = 'u123456789_mohammadia';
const DB_USER = 'u123456789_mohammadia';
const DB_PASS = 'your-database-password';

/* A long secret of your own (at least 16 characters). It opens setup.php (create the tables, set or
   reset the Shop, Employee and Bank passwords) and the Firebase import page. Keep it private. */
const SETUP_KEY = 'change-me-to-a-long-random-secret';

/* SMS (Alpha SMS, sms.net.bd). Paste the API key from your Alpha SMS dashboard. Keep it private.
   SMS_SENDER_ID: leave empty for non-masking; put your approved masking name (e.g. 'Mohammadia') once Alpha approves it. */
const SMS_API_KEY = '';
const SMS_SENDER_ID = '';
