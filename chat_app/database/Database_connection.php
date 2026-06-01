<?php
/**
 * PDO connection helper dedicated to the chat module.
 *
 * We point to the main restaurant database so chat data lives alongside the
 * rest of the system instead of using a standalone schema.
 */
class Database_connection
{
    private $host = 'localhost';
    private $database = 'hceeab2b55_restaurant';
    private $username = 'appuser';
    private $password = 'StrongPass1234';

    public function connect(): \PDO
    {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $this->host, $this->database);

        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $pdo = new \PDO($dsn, $this->username, $this->password, $options);

        // Ensure MySQL session timezone matches application timezone.
        // Using explicit offset +07:00 is generally simpler for portability.
        try {
            $pdo->exec("SET time_zone = '+07:00'");
        } catch (\PDOException $e) {
            // If setting session timezone fails (e.g. timezones not loaded),
            // we continue; application will still work but timestamps may differ.
            error_log('[DB][Timezone] Could not set session timezone: ' . $e->getMessage());
        }

        return $pdo;
    }
}

?>
