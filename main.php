<?php
/**
 * Manages Apache web servers on Windows and Linux.
 *
 * Every server is an instance of one shared Apache install, started with its own settings:
 * a folder for its logs and runtime files (its "root"), a document root and a port.
 * The config comes from files/httpd-windows.conf or files/httpd-linux.conf. The server's root is passed to Apache
 * on the command line, and its other values are written as defines to apachemgr.conf in its root before every start
 * and reload, which the config includes, so no server needs its own Apache and a reload picks up changed settings.
 *
 * A server's PID file is in its root, so stop(), reload() and isRunning() also work for a server
 * started by a different PHP-CLI process.
 */
class apachemgr{
    private static $procs = [];
    private static $apacheBin = null;

    public static function init():void{
        settings::set("shutup", false, false);

        self::migrateOldServers();

        self::$apacheBin = self::findApache();
        if(!is_string(self::$apacheBin) && !settings::read("shutup") && sysenv::terminalInfo()['tty']){
            echo "Failed to locate an existing Apache 2.4 install, would you like to install Apache now?\n";
            if(user_input::yesNo()){
                if(self::installApache()){
                    self::$apacheBin = self::findApache();
                }
                else{
                    echo "Failed to install Apache 2.4\n";
                }
            }
            else{
                echo "Not installing Apache, set the apachemgr setting shutup to true to stop this question\n";
            }
        }

        if(is_string(self::$apacheBin)){
            mklog(1, "Using Apache 2.4 binary " . self::$apacheBin);
        }
        else{
            mklog(2, "No Apache 2.4 binary found");
        }
    }

    //Server creation/deletion
    /**
     * Creates a new apache server.
     *
     * @param string $documentRoot The document root, where the server should serve files from, it is created if it does not exist.
     * @param string $name The name of the server.
     * @param string|false $serverRoot A folder for the server's logs and runtime files, or false for the default "apache/<id>" folder.
     * @param integer|false $port The port to listen on, or false for 80 + id (8080 + id on Linux when not root, as ports below 1024 need root).
     * @return integer|false The id of the new server on success or false on failure.
     */
    public static function newServer(string $documentRoot, string $name, string|false $serverRoot=false, int|false $port=false):int|false{
        $serverNumber = 1;
        while(settings::isset("servers/" . $serverNumber)){
            $serverNumber ++;
        }

        if(!is_string($serverRoot)){
            $serverRoot = getcwd() . DIRECTORY_SEPARATOR . "apache" . DIRECTORY_SEPARATOR . $serverNumber;
        }

        if(!is_int($port)){
            $port = (PHP_OS_FAMILY === 'Windows' || self::isRoot() ? 80 : 8080) + $serverNumber;
        }
        if($port < 1 || $port > 65535){
            mklog(2, 'Port ' . $port . ' is out of range');
            return false;
        }

        foreach(self::listServers() as $otherId => $other){
            if(isset($other['root']) && self::samePath($other['root'], $serverRoot)){
                mklog(2, 'Server root ' . $serverRoot . ' is already used by server ' . $otherId);
                return false;
            }
            if(($other['port'] ?? null) === $port){
                mklog(2, 'Port ' . $port . ' is already used by server ' . $otherId);
                return false;
            }
        }

        if(!files::ensureFolder($serverRoot)){
            mklog(2, 'Failed to create server root ' . $serverRoot);
            return false;
        }
        if(!files::ensureFolder($documentRoot)){
            mklog(2, 'Failed to create document root ' . $documentRoot);
            return false;
        }

        $info = [
            'name' => $name,
            'root' => realpath($serverRoot),
            'docRoot' => realpath($documentRoot),
            'port' => $port,
            'address' => null,
        ];

        if(!settings::set('servers/' . $serverNumber, $info)){
            mklog(2, 'Failed to save server info');
            return false;
        }

        mklog(1, 'Created apache server ' . $serverNumber . ' on port ' . $port);
        return $serverNumber;
    }
    /**
     * Deletes a server from the servers list and optionally removes its root folder.
     * The document root is only removed if it is inside the root folder.
     *
     * @param integer $serverNumber The id of the server.
     * @param boolean $deleteRoot Whether to remove the server's root folder (logs, runtime files and any own config) too.
     * @return boolean Indicates success, false if the server is running.
     */
    public static function deleteServer(int $serverNumber, bool $deleteRoot=false):bool{
        $info = self::serverInfo($serverNumber);
        if($info === null){
            mklog(2, 'Unable to find server number ' . $serverNumber);
            return false;
        }

        if(self::isRunning($serverNumber)){
            mklog(2, 'Cannot delete apache server ' . $serverNumber . ' while it is running');
            return false;
        }

        if(!settings::unset('servers/' . $serverNumber)){
            mklog(2, 'Unable to delete information for server ' . $serverNumber);
            return false;
        }

        if($deleteRoot && is_dir($info['root'])){
            return files::deleteFolder($info['root']);
        }

        return true;
    }

    //Server management
    /**
     * Starts a server and waits until its port accepts connections.
     *
     * @param integer $serverNumber The id of the server.
     * @return boolean Indicates success, false if it was already running.
     */
    public static function start(int $serverNumber):bool{
        $info = self::serverInfo($serverNumber);
        if($info === null){
            mklog(2, 'Failed to get info for server ' . $serverNumber);
            return false;
        }

        $running = self::pid($serverNumber);
        if($running !== null){
            mklog(2, 'Apache server ' . $serverNumber . ' is already running (pid ' . $running . ')');
            return false;
        }

        if(self::portInUse($info)){
            mklog(2, 'Cannot start server ' . $serverNumber . ' as port ' . $info['port'] . ' is already in use');
            return false;
        }

        foreach(['logs', 'run'] as $folder){
            if(!files::ensureFolder($info['root'] . DIRECTORY_SEPARATOR . $folder)){
                mklog(2, 'Failed to create ' . $folder . ' folder for server ' . $serverNumber);
                return false;
            }
        }
        if(!files::ensureFolder($info['docRoot'])){
            mklog(2, 'Failed to create document root for server ' . $serverNumber);
            return false;
        }

        $args = self::baseArgs($info);
        if($args === null){
            return false;
        }

        $test = self::runApache($args, ['-t']);
        if($test === null || $test[0] !== 0){
            mklog(2, 'Apache server ' . $serverNumber . ' config test failed: ' . ($test[1] ?? 'could not run apache'));
            return false;
        }

        if(PHP_OS_FAMILY !== 'Windows'){
            // NO_DETACH rather than FOREGROUND: both keep Apache as the process started here, but with FOREGROUND it stays in
            // PHP-CLI's process group, and Apache signals its whole group when it stops, which would stop PHP-CLI too.
            $args[] = '-DNO_DETACH';
        }

        // Console output goes to a file, an unread pipe would fill up and block Apache.
        $console = $info['root'] . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'console.log';
        $proc = @proc_open($args, [
            0 => ['file', self::nullDevice(), 'r'],
            1 => ['file', $console, 'a'],
            2 => ['file', $console, 'a'],
        ], $pipes, $info['root']);
        if(!is_resource($proc)){
            mklog(2, 'Failed to start apache process for server ' . $serverNumber);
            return false;
        }
        self::$procs[$serverNumber] = $proc;

        $timeout = (int) ($info['timeout'] ?? 10);
        $deadline = microtime(true) + $timeout;
        while(microtime(true) < $deadline){
            $status = proc_get_status($proc);
            if(!$status['running']){
                self::forget($serverNumber);
                mklog(2, 'Apache server ' . $serverNumber . ' exited while starting with code ' . $status['exitcode'] . ', see ' . $console . ' and the error.log next to it');
                return false;
            }
            if(self::portOpen($info)){
                mklog(1, 'Started apache server ' . $serverNumber . ' on port ' . $info['port'] . ' (pid ' . $status['pid'] . ')');
                return true;
            }
            usleep(100000);
        }

        mklog(2, 'Apache server ' . $serverNumber . ' did not start listening on port ' . $info['port'] . ' within ' . $timeout . ' seconds, stopping it');
        self::stop($serverNumber, false);
        return false;
    }
    /**
     * Gets the process handle from proc_open of a server's apache process.
     *
     * @param integer $serverNumber The id of the server.
     * @return mixed The process handle, or false if this PHP-CLI process did not start it or it is no longer running.
     */
    public static function getServerProc(int $serverNumber):mixed{
        return self::isRunning($serverNumber) && isset(self::$procs[$serverNumber]) ? self::$procs[$serverNumber] : false;
    }
    /**
     * Stops a server and waits for it to exit. It also works for a server started by another PHP-CLI process.
     * If it has not stopped by the server's timeout (15 seconds by default) it is killed.
     *
     * @param integer $serverNumber The id of the server.
     * @param boolean $graceful Let requests that are being handled finish first.
     * @return integer|false The exit code (0 when stopped normally or when started by another process), or false on failure.
     */
    public static function stop(int $serverNumber, bool $graceful=true):int|false{
        $info = self::serverInfo($serverNumber);
        if($info === null){
            mklog(2, 'Failed to get info for server ' . $serverNumber);
            return false;
        }

        $pid = self::pid($serverNumber);
        if($pid === null){
            mklog(2, 'Apache server ' . $serverNumber . ' is not running');
            return false;
        }

        // Signalled directly rather than with "httpd -k", which on Windows only works for an Apache installed as a service,
        // and on Linux reads the config first so fails if it has been broken since starting.
        if(PHP_OS_FAMILY === 'Windows'){
            $sent = self::windowsSignal($pid, 'shutdown');
            if(!$sent){
                mklog(2, 'Failed to send the shutdown signal to apache server ' . $serverNumber);
            }
        }
        else{
            // SIGWINCH is Apache's graceful stop, SIGTERM stops straight away.
            $signal = $graceful ? (defined('SIGWINCH') ? SIGWINCH : 28) : (defined('SIGTERM') ? SIGTERM : 15);
            if(function_exists('posix_kill')){
                $sent = posix_kill($pid, $signal);
            }
            else{
                exec('kill -' . $signal . ' ' . $pid . ' 2>/dev/null', $output, $code);
                $sent = $code === 0;
            }
            if(!$sent){
                mklog(2, 'Failed to signal apache server ' . $serverNumber);
            }
        }

        $timeout = (int) ($info['timeout'] ?? 15);
        if($sent){
            mklog(1, 'Waiting for apache server ' . $serverNumber . ' to stop');
            $deadline = microtime(true) + $timeout;
            while(microtime(true) < $deadline && self::processRunning($serverNumber, $pid)){
                usleep(200000);
            }
        }

        if(self::processRunning($serverNumber, $pid)){
            mklog(2, 'Killing apache server ' . $serverNumber . ' as it has not stopped' . ($sent ? ' after ' . $timeout . ' seconds' : ''));
            if(!sysenv::killProcess($pid, true)){
                mklog(2, 'Failed to kill apache server ' . $serverNumber . ' (pid ' . $pid . ')');
                return false;
            }
            usleep(500000);
        }

        $exit = 0;
        if(isset(self::$procs[$serverNumber])){
            $exit = proc_close(self::$procs[$serverNumber]);
            unset(self::$procs[$serverNumber]);
        }

        mklog(1, 'Stopped apache server ' . $serverNumber);
        return $exit;
    }
    /**
     * Stops every running server.
     *
     * @param boolean $graceful Let requests that are being handled finish first.
     * @return boolean Whether they all stopped.
     */
    public static function stopAll(bool $graceful=true):bool{
        $allStopped = true;
        foreach(array_keys(self::listServers()) as $serverNumber){
            if(self::isRunning((int) $serverNumber) && self::stop((int) $serverNumber, $graceful) === false){
                $allStopped = false;
            }
        }
        return $allStopped;
    }
    /**
     * Stops a server if it is running, then starts it. reload() applies changes without stopping it.
     *
     * @param integer $serverNumber The id of the server.
     * @return boolean Indicates success.
     */
    public static function restart(int $serverNumber):bool{
        if(self::isRunning($serverNumber) && self::stop($serverNumber) === false){
            return false;
        }
        return self::start($serverNumber);
    }
    /**
     * Makes a running server read its settings and config again, without dropping requests that are being handled,
     * e.g. after changing its port or document root, or editing its config.
     * The config is tested first, so a broken config leaves the server running with the old one.
     *
     * @param integer $serverNumber The id of the server.
     * @return boolean Indicates success.
     */
    public static function reload(int $serverNumber):bool{
        $info = self::serverInfo($serverNumber);
        if($info === null || self::pid($serverNumber) === null){
            mklog(2, 'Cannot reload apache server ' . $serverNumber . ' as it is not running');
            return false;
        }

        $args = self::baseArgs($info);
        if($args === null){
            return false;
        }

        $test = self::runApache($args, ['-t']);
        if($test === null || $test[0] !== 0){
            mklog(2, 'Not reloading apache server ' . $serverNumber . ', its config test failed: ' . ($test[1] ?? 'could not run apache'));
            return false;
        }

        if(PHP_OS_FAMILY === 'Windows'){
            if(!self::windowsSignal(self::pid($serverNumber) ?? 0, 'restart')){
                mklog(2, 'Failed to send the restart signal to apache server ' . $serverNumber);
                return false;
            }
        }
        else{
            $result = self::runApache($args, ['-k', 'graceful']);
            if($result === null || $result[0] !== 0){
                mklog(2, 'Failed to reload apache server ' . $serverNumber . (isset($result[1]) ? ': ' . $result[1] : ''));
                return false;
            }
        }

        mklog(1, 'Reloaded apache server ' . $serverNumber);
        return true;
    }
    /**
     * Tests a server's config.
     *
     * @param integer $serverNumber The id of the server.
     * @return boolean Whether the config is valid.
     */
    public static function test(int $serverNumber):bool{
        $info = self::serverInfo($serverNumber);
        if($info === null){
            mklog(2, 'Failed to get info for server ' . $serverNumber);
            return false;
        }

        $args = self::baseArgs($info);
        if($args === null){
            return false;
        }

        $result = self::runApache($args, ['-t']);
        if($result === null || $result[0] !== 0){
            mklog(2, 'Apache server ' . $serverNumber . ' config test failed: ' . ($result[1] ?? 'could not run apache'));
            return false;
        }
        return true;
    }
    /**
     * Checks if a server is running, whichever PHP-CLI process started it.
     *
     * @param integer $serverNumber The id of the server.
     * @param boolean $deleteProcIfNotRunning Kept for compatibility, a finished process is always forgotten.
     * @return boolean Whether the server is running.
     */
    public static function isRunning(int $serverNumber, bool $deleteProcIfNotRunning=true):bool{
        return self::pid($serverNumber) !== null;
    }
    /**
     * Gets the process id of a server's main apache process.
     *
     * @param integer $serverNumber The id of the server.
     * @return integer|null The process id, or null if it is not running.
     */
    public static function pid(int $serverNumber):?int{
        if(isset(self::$procs[$serverNumber])){
            $status = proc_get_status(self::$procs[$serverNumber]);
            if($status['running']){
                return $status['pid'];
            }
            self::forget($serverNumber);
            return null;
        }

        // Not started by this process, use the PID file.
        $info = self::serverInfo($serverNumber);
        if($info === null){
            return null;
        }
        $pidFile = self::pidFile($info);
        clearstatcache(true, $pidFile);
        $pid = is_file($pidFile) ? (int) trim((string) @file_get_contents($pidFile)) : 0;
        if($pid < 1){
            return null;
        }

        // A PID file left behind after a crash can name a process id that has since been reused by something else.
        $name = sysenv::processName($pid);
        return ($name !== null && preg_match('/^(httpd|apache2?)(\.exe)?$/i', $name) === 1 && self::processAlive($pid)) ? $pid : null;
    }

    //Server settings
    /**
     * Sets the address and port a server listens on, it takes effect on the next start or reload.
     *
     * @param string|integer $identifier Either the server id (integer) or a string to a custom conf file.
     * @param string $listen A port, e.g. "81", or an address and port, e.g. "127.0.0.1:81" or "[::1]:81".
     * @return boolean Indicates success.
     */
    public static function setServerListen(string|int $identifier, string $listen):bool{
        $parsed = self::parseListen($listen);
        if($parsed === null){
            mklog(2, 'Invalid listen value ' . $listen);
            return false;
        }

        if(is_string($identifier)){
            return self::setConfDirective($identifier, "Listen", $listen);
        }

        $info = self::serverInfo($identifier);
        if($info === null){
            return false;
        }
        [$info['address'], $info['port']] = $parsed;
        return self::saveServerInfo($identifier, $info);
    }
    /**
     * Sets the port a server listens on, keeping its address, it takes effect on the next start or reload.
     *
     * @param integer $serverNumber The id of the server.
     * @param integer $port The port, 1 to 65535.
     * @return boolean Indicates success.
     */
    public static function setServerPort(int $serverNumber, int $port):bool{
        $info = self::serverInfo($serverNumber);
        if($info === null || $port < 1 || $port > 65535){
            mklog(2, 'Invalid server ' . $serverNumber . ' or port ' . $port);
            return false;
        }
        $info['port'] = $port;
        return self::saveServerInfo($serverNumber, $info);
    }
    /**
     * Sets or removes a server's own config file, used instead of apachemgr's shared one.
     * Start from a copy of the shared config (setConfDirective() with the server id makes one in the server's root folder),
     * it must keep the PidFile line and the Include of ${SITE_ROOT}/apachemgr.conf.
     *
     * @param integer $serverNumber The id of the server.
     * @param string|false $conf The config file, or false to go back to the shared config.
     * @return boolean Indicates success.
     */
    public static function setServerConf(int $serverNumber, string|false $conf):bool{
        $info = self::serverInfo($serverNumber);
        if($info === null){
            mklog(2, 'Failed to get info for server ' . $serverNumber);
            return false;
        }
        if(is_string($conf)){
            if(!is_file($conf)){
                mklog(2, 'Config file ' . $conf . ' does not exist');
                return false;
            }
            $info['conf'] = realpath($conf);
        }
        else{
            unset($info['conf']);
        }
        return self::saveServerInfo($serverNumber, $info);
    }
    /**
     * Sets a server's document root, it takes effect on the next start or reload.
     *
     * @param string|integer $identifier Either the id of the server (integer) or a string to a custom conf file.
     * @param string $docDir The folder to serve files from, it is created if it does not exist.
     * @return boolean Indicates success.
     */
    public static function setServerDocRoot(string|int $identifier, string $docDir):bool{
        if(!files::ensureFolder($docDir)){
            mklog(2, 'Failed to create document root ' . $docDir);
            return false;
        }

        if(is_string($identifier)){
            $docDir = rtrim(str_replace("\\", "/", realpath($docDir)), "/");
            return self::setConfDirective($identifier, "Define DOCROOT", "\"" . $docDir . "\"");
        }

        $info = self::serverInfo($identifier);
        if($info === null){
            return false;
        }
        $info['docRoot'] = realpath($docDir);
        return self::saveServerInfo($identifier, $info);
    }
    /**
     * Sets the PHP install a server's Apache loads PHP from, on Windows it must be a thread safe build.
     * By default the PHP running PHP-CLI is used on Windows, and the libapache2-mod-php module matching it on Linux.
     *
     * @param string|integer $identifier Either the id of the server (integer) or a string to a custom conf file.
     * @param string $phpDir The PHP folder on Windows (with php8apache2_4.dll in it), or the libphp*.so file on Linux.
     * @return boolean Indicates success.
     */
    public static function setServerPhpRoot(string|int $identifier, string $phpDir):bool{
        $phpDir = rtrim(str_replace("\\", "/", $phpDir), "/");

        if(is_string($identifier)){
            return self::setConfDirective($identifier, "Define PHPROOT", "\"" . $phpDir . "\"");
        }

        $info = self::serverInfo($identifier);
        if($info === null){
            return false;
        }
        $info['defines'][PHP_OS_FAMILY === 'Windows' ? 'PHP_DIR' : 'PHP_MODULE'] = $phpDir;
        return self::saveServerInfo($identifier, $info);
    }
    /**
     * Sets the first line in a file that begins with a directive, e.g. "Listen", to the directive followed by a value.
     * For a server id, the server is first given its own copy of the shared httpd.conf (in its root folder),
     * so the change only affects that server. Later updates to apachemgr's shared config then do not reach it.
     *
     * @param string|integer $identifier Either the id of the server (integer) or a string to any text file.
     * @param string $directive The text the line begins with.
     * @param string $value The value to set the directive to.
     * @return boolean Indicates success.
     */
    public static function setConfDirective(string|int $identifier, string $directive, string $value):bool{
        if(is_int($identifier)){
            $identifier = self::ownConfFile($identifier);
            if(!is_string($identifier)){
                return false;
            }
        }

        return txtrw::replaceLineBeginingWith($identifier, $directive, $directive . " " . $value, ['#']);
    }
    /**
     * Reads a conf file and tries to put it into an array, this is only for reading, the original conf cannot be made with the output of this function.
     *
     * @param string|integer $identifier Either the id of the server (integer) or a string to a custom conf file.
     * @return array|false The data on success or false on failure.
     */
    public static function readConf(string|int $identifier):array|false{
        $return = [];

        if(is_int($identifier)){
            $info = self::serverInfo($identifier);
            if($info === null){
                return false;
            }
            $identifier = self::confFile($info);
        }

        $lines = @file($identifier, FILE_IGNORE_NEW_LINES);
        if(!is_array($lines)){
            mklog(2, "Failed to open file " . $identifier);
            return false;
        }

        $sections = [];
        foreach($lines as $line){
            $line = trim($line);
            if($line === "" || $line[0] === "#"){
                continue;
            }

            if(str_starts_with($line, "</")){
                array_pop($sections);
                continue;
            }
            if($line[0] === "<"){
                $sections[] = rtrim(substr($line, 1), ">");
                continue;
            }

            // At the top level every word is a level (e.g. LoadModule name file), inside a section it is the directive and the rest of the line.
            $path = array_merge($sections, self::splitConfLine($line, empty($sections) ? PHP_INT_MAX : 2));
            $value = array_pop($path);

            $target = &$return;
            foreach($path as $key){
                if(!isset($target[$key])){
                    $target[$key] = [];
                }
                elseif(!is_array($target[$key])){
                    $target[$key] = [$target[$key]];
                }
                $target = &$target[$key];
            }

            if(!is_array($target)){
                $target = [$target, $value];
            }
            elseif(empty($target)){
                $target = $value;
            }
            else{
                $target[] = $value;
            }
            unset($target);
        }

        return $return;
    }
    /**
     * Splits a config line at spaces that are not inside double quotes, into at most $limit parts. Quotes are kept.
     */
    private static function splitConfLine(string $line, int $limit):array{
        $parts = [];
        $current = "";
        $inQuotes = false;
        $length = strlen($line);
        for($i = 0; $i < $length; $i++){
            $char = $line[$i];
            if($char === '"' && ($i === 0 || $line[$i - 1] !== "\\")){
                $inQuotes = !$inQuotes;
            }
            elseif(($char === " " || $char === "\t") && !$inQuotes && count($parts) < $limit - 1){
                if($current !== ""){
                    $parts[] = $current;
                    $current = "";
                }
                continue;
            }
            $current .= $char;
        }
        $current = trim($current);
        if($current !== ""){
            $parts[] = $current;
        }
        return $parts;
    }

    //Server information
    /**
     * Gets a server's root folder, where its logs, runtime files and any own config are.
     *
     * @param integer $serverNumber The id of the server.
     * @return string|false The folder on success or false on failure.
     */
    public static function getServerRoot(int $serverNumber):string|false{
        return self::serverInfo($serverNumber)['root'] ?? false;
    }
    /**
     * Gets a server's document root, where it serves files from.
     *
     * @param integer $serverNumber The id of the server.
     * @return string|false The folder on success or false on failure.
     */
    public static function getServerDocRoot(int $serverNumber):string|false{
        return self::serverInfo($serverNumber)['docRoot'] ?? false;
    }
    /**
     * Gets the port number a server runs on.
     *
     * @param integer $serverNumber The id of the server.
     * @return integer|false The port on success or false on failure.
     */
    public static function getServerPort(int $serverNumber):int|false{
        $info = self::serverInfo($serverNumber);
        if($info === null){
            mklog(2, 'Failed to get info for server ' . $serverNumber);
            return false;
        }
        return $info['port'];
    }
    /**
     * Lists all the servers.
     *
     * @return array Server id => ['name', 'root', 'docRoot', 'port', 'address' (null for every address), and any 'siteName', 'conf', 'defines', 'timeout', 'apache'].
     */
    public static function listServers():array{
        $servers = settings::read('servers');
        return is_array($servers) ? $servers : [];
    }

    //Apache install
    /**
     * Finds the Apache binary, the apacheBinary setting is used first if it is set.
     * On Debian/Ubuntu it is /usr/sbin/apache2, which is not on a normal user's PATH.
     *
     * @return string|null The full path, or null if Apache isn't found.
     */
    public static function findApache():?string{
        $isWin = PHP_OS_FAMILY === 'Windows';

        $candidates = [];

        $setting = settings::read('apacheBinary');
        if(is_string($setting) && $setting !== ''){
            $candidates[] = $setting;
        }

        foreach($isWin ? ['httpd'] : ['apache2', 'httpd'] as $name){
            $found = cmd::which($name);
            if(is_string($found)){
                $candidates[] = $found;
            }
        }

        if($isWin){
            $localAppData = getenv('LOCALAPPDATA');
            if(is_string($localAppData) && $localAppData !== ''){
                $candidates[] = $localAppData . '\\Programs\\Apache24\\bin\\httpd.exe';
            }

            $programFiles = getenv('ProgramFiles') ?: 'C:\\Program Files';
            $candidates[] = 'C:\\Apache24\\bin\\httpd.exe';
            $candidates[] = $programFiles . '\\Apache24\\bin\\httpd.exe';
            $candidates[] = $programFiles . '\\Apache Software Foundation\\Apache2.4\\bin\\httpd.exe';
            $candidates[] = 'C:\\xampp\\apache\\bin\\httpd.exe';
        }
        else{
            $candidates[] = '/usr/sbin/apache2';            // Debian/Ubuntu
            $candidates[] = '/usr/sbin/httpd';              // RHEL/Fedora
            $candidates[] = '/usr/local/apache2/bin/httpd'; // built from source
        }

        // Must exist and actually be Apache 2.4.
        foreach(array_unique($candidates) as $path){
            if(!is_file($path) || (!$isWin && !is_executable($path))){
                continue;
            }
            exec(cmd::arg($path) . ' -v 2>&1', $output, $code);
            if($code === 0 && str_contains(implode("\n", $output), 'Server version: Apache/2.4')){
                return $path;
            }
            $output = [];
        }

        return null;
    }
    /**
     * Installs Apache 2.4 (and on Linux the PHP module for it).
     * On Windows it is the latest Apache Lounge build in %LOCALAPPDATA%\Programs\Apache24, on Debian/Ubuntu it is apt's apache2.
     *
     * @return boolean Indicates success.
     */
    public static function installApache():bool{
        if(PHP_OS_FAMILY === 'Windows'){
            return self::windowsInstallApache();
        }
        if(sysenv::matches(["debian","ubuntu"])){
            return self::ubuntuInstallApache();
        }

        mklog(2, "Installing Apache is only supported on Windows and Debian/Ubuntu, install Apache 2.4 and set the apacheBinary setting");
        return false;
    }

    //Private functions
    private static function serverInfo(int $serverNumber):?array{
        $info = settings::read('servers/' . $serverNumber);
        if(!is_array($info) || !isset($info['root'], $info['docRoot'], $info['port']) || !is_int($info['port'])){
            return null;
        }
        $info['id'] = $serverNumber;
        $info['address'] = is_string($info['address'] ?? null) && $info['address'] !== '' ? $info['address'] : null;
        $info['defines'] = is_array($info['defines'] ?? null) ? $info['defines'] : [];
        return $info;
    }
    private static function saveServerInfo(int $serverNumber, array $info):bool{
        unset($info['id']);
        if(empty($info['defines'])){
            unset($info['defines']);
        }
        return settings::set('servers/' . $serverNumber, $info, true);
    }
    /**
     * Servers made by older versions each had their own Apache install with its own httpd.conf,
     * this reads their port and document root so they run as instances of the shared install instead.
     */
    private static function migrateOldServers():void{
        foreach(self::listServers() as $serverNumber => $info){
            if(is_array($info) && isset($info['listen']) && is_string($info['listen'])){
                // From a test build of 1.7.0 that saved the Listen value.
                $listen = self::parseListen($info['listen']);
                unset($info['listen']);
                if($listen !== null){
                    [$info['address'], $info['port']] = $listen;
                }
                settings::set('servers/' . $serverNumber, $info, true);
                continue;
            }
            if(!is_array($info) || isset($info['port']) || !isset($info['root'])){
                continue;
            }

            $conf = $info['root'] . DIRECTORY_SEPARATOR . 'conf' . DIRECTORY_SEPARATOR . 'httpd.conf';
            $lines = @file($conf, FILE_IGNORE_NEW_LINES);
            if(!is_array($lines)){
                mklog(2, 'Cannot update apache server ' . $serverNumber . ' to this version as ' . $conf . ' cannot be read');
                continue;
            }

            $listen = null;
            $docRoot = null;
            foreach($lines as $line){
                $line = trim($line);
                if($listen === null && preg_match('/^Listen\s+(\S+)/i', $line, $m)){
                    $listen = self::parseListen($m[1]);
                }
                elseif($docRoot === null && preg_match('/^Define\s+DOCROOT\s+"?([^"]+)"?/i', $line, $m)){
                    $docRoot = trim($m[1]);
                }
            }

            if($listen === null || $docRoot === null){
                mklog(2, 'Cannot update apache server ' . $serverNumber . ' to this version as its port or document root is not in ' . $conf);
                continue;
            }

            [$info['address'], $info['port']] = $listen;
            $info['docRoot'] = $docRoot;
            if(settings::set('servers/' . $serverNumber, $info, true)){
                mklog(1, 'Updated apache server ' . $serverNumber . ' to run from the shared Apache install, its own Apache in ' . $info['root'] . ' is no longer used');
            }
        }
    }
    private static function apacheBinary(array $info):?string{
        if(isset($info['apache']) && is_string($info['apache'])){
            return $info['apache'];
        }
        if(self::$apacheBin === null){
            self::$apacheBin = self::findApache();
        }
        return self::$apacheBin;
    }
    private static function confFile(array $info):string{
        if(isset($info['conf']) && is_string($info['conf']) && $info['conf'] !== ''){
            return $info['conf'];
        }
        return __DIR__ . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'httpd-windows.conf' : 'httpd-linux.conf');
    }
    /**
     * Gives a server its own copy of the shared config, if it does not have its own config already.
     */
    private static function ownConfFile(int $serverNumber):string|false{
        $info = self::serverInfo($serverNumber);
        if($info === null){
            mklog(2, 'Failed to get info for server ' . $serverNumber);
            return false;
        }

        if(isset($info['conf']) && is_string($info['conf']) && $info['conf'] !== ''){
            return $info['conf'];
        }

        $own = $info['root'] . DIRECTORY_SEPARATOR . 'httpd.conf';
        if(!is_file($own) && !files::copyFile(self::confFile($info), $own)){
            mklog(2, 'Failed to copy the config for server ' . $serverNumber);
            return false;
        }

        $info['conf'] = $own;
        if(!self::saveServerInfo($serverNumber, $info)){
            return false;
        }
        mklog(1, 'Apache server ' . $serverNumber . ' now has its own config ' . $own);
        return $own;
    }
    /**
     * Writes the server's settings as defines to apachemgr.conf in its root, which the config includes,
     * and gives the apache command for it, shared by start, -t and -k so they always match.
     * Only SITE_ROOT is on the command line, as it says where apachemgr.conf is and never changes for a server.
     */
    private static function baseArgs(array $info):?array{
        $apache = self::apacheBinary($info);
        if($apache === null || !is_file($apache)){
            mklog(2, 'Apache 2.4 is not installed, install it or set the apacheBinary setting');
            return null;
        }

        $conf = self::confFile($info);
        if(!is_file($conf)){
            mklog(2, 'Config file ' . $conf . ' for apache server ' . $info['id'] . ' does not exist');
            return null;
        }

        $defines = [
            'SITE_PORT' => (string) $info['port'],
            'SITE_LISTEN' => self::listenValue($info),
            'DOC_ROOT' => self::fwd($info['docRoot']),
        ];
        if(isset($info['siteName']) && is_string($info['siteName']) && $info['siteName'] !== ''){
            $defines['SITE_NAME'] = $info['siteName'];
        }

        // A php.ini in the server's root is used for just that server.
        $ownPhpIni = is_file($info['root'] . DIRECTORY_SEPARATOR . 'php.ini');

        if(PHP_OS_FAMILY === 'Windows'){
            // httpd.exe is in <APACHE_DIR>\bin, PHP is the (thread safe) PHP running PHP-CLI.
            $defines['APACHE_DIR'] = self::fwd(dirname($apache, 2));
            $defines['PHP_DIR'] = self::fwd(dirname(PHP_BINARY));
            // Otherwise PHP-CLI's php.ini, as on Windows the extensions to load are only listed in php.ini.
            $phpIni = php_ini_loaded_file();
            $defines['PHP_INI_DIR'] = self::fwd($ownPhpIni ? $info['root'] : (is_string($phpIni) ? dirname($phpIni) : dirname(PHP_BINARY)));
        }
        else{
            if(!isset($info['defines']['PHP_MODULE'])){
                $module = self::findPhpModule();
                if($module === null){
                    mklog(2, 'No PHP module for Apache found, install libapache2-mod-php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION);
                    return null;
                }
                $defines['PHP_MODULE'] = $module;
            }
            // Otherwise the system's apache2 php.ini (/etc/php/X.Y/apache2/php.ini), which loads extensions from conf.d.
            if($ownPhpIni){
                $defines['PHP_INI_DIR'] = self::fwd($info['root']);
            }
        }

        // Per server extras, these can also override the ones above.
        foreach($info['defines'] as $name => $value){
            if(!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $name) || $name === 'SITE_ROOT'){
                mklog(2, 'Invalid define name ' . $name . ' for apache server ' . $info['id']);
                return null;
            }
            $defines[$name] = (string) $value;
        }

        $file = "# Written by apachemgr from the servers/" . $info['id'] . " setting before every start and reload, changes here are overwritten.\n";
        foreach($defines as $name => $value){
            if(preg_match('/["\r\n]/', $value)){
                mklog(2, 'The value of ' . $name . ' for apache server ' . $info['id'] . ' cannot contain a double quote or new line');
                return null;
            }
            $file .= 'Define ' . $name . ' "' . $value . '"' . "\n";
        }
        if(file_put_contents($info['root'] . DIRECTORY_SEPARATOR . 'apachemgr.conf', $file) === false){
            mklog(2, 'Failed to write apachemgr.conf for apache server ' . $info['id']);
            return null;
        }

        if(str_contains($info['root'], '"')){
            mklog(2, 'The root folder of apache server ' . $info['id'] . ' cannot contain a double quote');
            return null;
        }
        return [$apache, '-f', self::fwd($conf), '-C', 'Define SITE_ROOT "' . self::fwd($info['root']) . '"'];
    }
    /**
     * Splits "81", "127.0.0.1:81" or "[::1]:81" into [address or null, port].
     */
    private static function parseListen(string $listen):?array{
        if(!preg_match('/^(?:(\[[0-9A-Fa-f:.]+\]|\d{1,3}(?:\.\d{1,3}){3}):)?(\d{1,5})$/', trim($listen), $m)){
            return null;
        }
        $port = (int) $m[2];
        $address = $m[1] === '' ? null : trim($m[1], '[]');
        if($port < 1 || $port > 65535 || ($address !== null && filter_var($address, FILTER_VALIDATE_IP) === false)){
            return null;
        }
        return [$address, $port];
    }
    /**
     * The value for Apache's Listen line, IPv6 addresses go in square brackets.
     */
    private static function listenValue(array $info):string{
        if($info['address'] === null){
            return (string) $info['port'];
        }
        return (str_contains($info['address'], ':') ? '[' . $info['address'] . ']' : $info['address']) . ':' . $info['port'];
    }
    /**
     * Runs a short apache command (-t, -k ...).
     *
     * @return array|null [exit code, output on one line], or null if it could not run.
     */
    private static function runApache(array $baseArgs, array $extra):?array{
        $proc = @proc_open(
            [...$baseArgs, ...$extra],
            [
                0 => ['file', self::nullDevice(), 'r'],
                1 => ['pipe', 'w'],
                2 => ['redirect', 1],
            ],
            $pipes
        );
        if(!is_resource($proc)){
            mklog(2, 'Failed to run ' . $baseArgs[0]);
            return null;
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($proc), trim(preg_replace('/\s+/', ' ', (string) $output))];
    }
    /**
     * Must match the PidFile line in the config.
     */
    private static function pidFile(array $info):string{
        return $info['root'] . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'logs' : 'run') . DIRECTORY_SEPARATOR . 'httpd.pid';
    }
    /**
     * Signals an Apache started from the command line on Windows. Its main process waits on the named events
     * ap<pid>_shutdown and ap<pid>_restart, which is what "httpd -k" uses for Apache running as a service.
     */
    private static function windowsSignal(int $pid, string $event):bool{
        if($pid < 1 || !in_array($event, ['shutdown', 'restart'], true)){
            return false;
        }
        [$code] = windowscmd::powershell(
            'try{ $e = [System.Threading.EventWaitHandle]::OpenExisting("ap' . $pid . '_' . $event . '"); [void]$e.Set(); $e.Dispose(); exit 0 }' . "\r\n" .
            'catch{ exit 1 }'
        );
        return $code === 0;
    }
    private static function processRunning(int $serverNumber, int $pid):bool{
        if(isset(self::$procs[$serverNumber])){
            return proc_get_status(self::$procs[$serverNumber])['running'];
        }
        return self::processAlive($pid);
    }
    /**
     * Whether a process exists and has not exited. On Linux a process that has exited stays as a "zombie" until the process
     * that started it checks on it, so a server stopped by a different PHP-CLI process than the one that started it looks
     * like it is still there until then.
     */
    private static function processAlive(int $pid):bool{
        if(sysenv::processName($pid) === null){
            return false;
        }
        if(PHP_OS_FAMILY === 'Windows'){
            return true;
        }
        $stat = @file_get_contents("/proc/$pid/stat");
        $close = is_string($stat) ? strrpos($stat, ')') : false;
        // The state is the first field after the name, Z is a zombie and X is dead.
        return $close === false || !in_array(substr($stat, $close + 2, 1), ['Z', 'X'], true);
    }
    private static function forget(int $serverNumber):void{
        if(isset(self::$procs[$serverNumber])){
            proc_close(self::$procs[$serverNumber]);
            unset(self::$procs[$serverNumber]);
        }
    }
    /**
     * The address to check a server's port on, the address it listens on or localhost when it listens on all of them.
     */
    private static function probeAddress(array $info):string{
        $address = $info['address'];
        if($address === null || $address === '0.0.0.0'){
            return '127.0.0.1';
        }
        if($address === '::'){
            return '[::1]';
        }
        return str_contains($address, ':') ? '[' . $address . ']' : $address;
    }
    private static function portOpen(array $info):bool{
        $socket = @fsockopen(self::probeAddress($info), $info['port'], $errno, $errstr, 0.2);
        if($socket){
            fclose($socket);
            return true;
        }
        return false;
    }
    private static function portInUse(array $info):bool{
        return self::portOpen($info);
    }
    /**
     * The libphp module matching the PHP running PHP-CLI, else the newest installed one.
     */
    private static function findPhpModule():?string{
        $dir = '/usr/lib/apache2/modules';
        $exact = $dir . '/libphp' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.so';
        if(is_file($exact)){
            return $exact;
        }

        $any = glob($dir . '/libphp*.so') ?: [];
        if(empty($any)){
            return null;
        }

        rsort($any, SORT_NATURAL);
        mklog(2, 'Using ' . $any[0] . ' as there is no PHP module for PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ', the website will run on a different PHP to PHP-CLI');
        return $any[0];
    }
    private static function ubuntuInstallApache():bool{
        if(!linuxcmd::aptInstall("apache2")){
            mklog(2, "Failed to install apache2");
            return false;
        }

        // The PHP module for the same PHP as PHP-CLI, the plain libapache2-mod-php is the distribution's default PHP, which can be a different version.
        $module = 'libapache2-mod-php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        if(!linuxcmd::aptInstall($module)){
            mklog(2, "Failed to install " . $module);
            return false;
        }

        // Installing apache2 starts its own server on port 80, which apachemgr does not use.
        if(cmd::which('systemctl') !== null && linuxcmd::sudo("systemctl disable --now apache2") !== 0){
            mklog(2, "Failed to stop and disable the system apache2 service, it may still be using port 80");
        }

        return true;
    }
    private static function windowsInstallApache():bool{
        $localAppData = getenv('LOCALAPPDATA');
        if(!is_string($localAppData) || $localAppData === ''){
            mklog(2, "Failed to read the LOCALAPPDATA environment variable");
            return false;
        }
        $apacheDir = $localAppData . '\\Programs\\Apache24';

        if(is_file($apacheDir . '\\bin\\httpd.exe')){
            mklog(1, "Apache is already in $apacheDir");
            return true;
        }

        $arch = sysenv::architecture();
        if(!in_array($arch, ['amd64', 'x86'], true)){
            mklog(2, "Apache Lounge only has x64 and x86 builds of Apache, not $arch");
            return false;
        }

        // Apache Lounge removes old builds when a new one comes out, so read the current link from the download page.
        $page = @file_get_contents('https://www.apachelounge.com/download/', false, stream_context_create(['http' => ['header' => 'User-Agent: ' . downloader::userAgent() . "\r\n", 'timeout' => 20]]));
        $pattern = $arch === 'amd64' ? 'win64' : 'win32';
        if(!is_string($page) || !preg_match('#(?:https://www\.apachelounge\.com)?/download/VS\d+/binaries/httpd-2\.4\.\d+-\d+-' . $pattern . '-VS\d+\.zip#i', $page, $match)){
            mklog(2, "Failed to find the Apache download on the Apache Lounge download page, download Apache 2.4 from https://www.apachelounge.com/download/ and set the apacheBinary setting to its bin\\httpd.exe");
            return false;
        }
        $downloadUrl = str_starts_with($match[0], 'https://') ? $match[0] : 'https://www.apachelounge.com' . $match[0];

        // The Visual C++ runtime: PHP running proves one is installed, but one older than Apache was built with can make it crash.
        if(preg_match('/(14\.\d+\.\d+)/', $page, $vcMatch)){
            $vc = windowscmd::vcRuntimeVersion("14.0", $arch) ?? "0";
            if(version_compare($vc, $vcMatch[1], '<')){
                mklog(2, "The Visual C++ runtime $vc is older than the " . $vcMatch[1] . " Apache Lounge recommends, if Apache crashes install the newer one from https://aka.ms/vc14/vc_redist." . ($arch === 'amd64' ? 'x64' : 'x86') . ".exe (needs admin)");
            }
        }

        echo "Downloading Apache 2.4 from Apache Lounge\n";
        $zipFile = 'temp' . DIRECTORY_SEPARATOR . 'apachemgr' . DIRECTORY_SEPARATOR . basename(parse_url($downloadUrl, PHP_URL_PATH));
        if(!downloader::downloadFile($downloadUrl, $zipFile)){
            mklog(2, "Failed to download Apache from $downloadUrl");
            return false;
        }

        $zip = new ZipArchive;
        if($zip->open($zipFile, ZipArchive::CHECKCONS) !== true){
            mklog(2, "Failed to open $zipFile");
            @unlink($zipFile);
            return false;
        }
        if($zip->locateName('Apache24/bin/httpd.exe') === false && $zip->locateName('Apache24\\bin\\httpd.exe') === false){
            $zip->close();
            @unlink($zipFile);
            mklog(2, "The downloaded zip has no Apache24\\bin\\httpd.exe");
            return false;
        }

        // A folder left by an install that did not finish (it has no httpd.exe, checked above).
        if(is_dir($apacheDir) && !files::deleteFolder($apacheDir)){
            $zip->close();
            @unlink($zipFile);
            mklog(2, "Failed to remove the unfinished Apache install in $apacheDir");
            return false;
        }

        // Extracted straight into place rather than into a folder that is then renamed: on Windows a rename is refused
        // ("Access is denied") while antivirus is still scanning the new files, which it does as soon as they are written.
        $extracted = true;
        for($i = 0; $i < $zip->numFiles; $i++){
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if(!str_starts_with($name, 'Apache24/')){
                continue;
            }
            $relative = trim(substr($name, strlen('Apache24/')), '/');
            if($relative === '' || in_array('..', explode('/', $relative), true)){
                continue;
            }
            $target = $apacheDir . '\\' . str_replace('/', '\\', $relative);

            if(str_ends_with($name, '/')){
                $extracted = files::ensureFolder($target) && $extracted;
                continue;
            }

            $stream = $zip->getStream($zip->getNameIndex($i));
            $out = files::ensureFolder(dirname($target)) ? @fopen($target, 'wb') : false;
            if($stream === false || $out === false || stream_copy_to_stream($stream, $out) === false){
                $extracted = false;
            }
            if(is_resource($stream)){
                fclose($stream);
            }
            if(is_resource($out)){
                fclose($out);
            }
            if(!$extracted){
                mklog(2, "Failed to extract $name to $target");
                break;
            }
        }
        $zip->close();
        @unlink($zipFile);

        if(!$extracted || !is_file($apacheDir . '\\bin\\httpd.exe')){
            files::deleteFolder($apacheDir);
            mklog(2, "Failed to extract Apache into $apacheDir");
            return false;
        }

        exec(cmd::arg($apacheDir . '\\bin\\httpd.exe') . ' -v 2>&1', $output, $code);
        if($code !== 0){
            mklog(2, "The downloaded Apache does not run: " . implode(' ', $output));
            return false;
        }

        mklog(1, "Installed Apache 2.4 to $apacheDir");
        return true;
    }
    private static function isRoot():bool{
        return function_exists('posix_geteuid') ? posix_geteuid() === 0 : trim((string) @shell_exec('id -u 2>/dev/null')) === '0';
    }
    private static function nullDevice():string{
        return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    }
    private static function fwd(string $path):string{
        return str_replace('\\', '/', $path);
    }
    private static function samePath(string $a, string $b):bool{
        $a = rtrim(self::fwd($a), '/');
        $b = rtrim(self::fwd($b), '/');
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($a, $b) === 0 : $a === $b;
    }
}
