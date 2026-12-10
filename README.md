# apachemgr
apachemgr is a PHP-CLI package that manages Apache web servers on Windows and Linux (tested on Ubuntu).

See https://www.tomgriffiths.net/php-cli/docs/packages/apachemgr.html.

## How it works
There is one Apache 2.4 install, and each server is an instance of it started with its own settings, so several servers can run at once without installing Apache several times.
- **Windows**: the latest Apache Lounge build in `%LOCALAPPDATA%\Programs\Apache24`, running PHP from the (thread safe) PHP that runs PHP-CLI.
- **Debian/Ubuntu**: apt's `apache2`, with `libapache2-mod-phpX.Y` for the same PHP version as PHP-CLI. The system's own apache2 service is disabled.

If Apache is not found, apachemgr asks to install it at startup. Set the `apacheBinary` setting to use an Apache somewhere else, or set `shutup` to true to stop the question.

Every server uses the shared config in `files/httpd-windows.conf` or `files/httpd-linux.conf`. Apache is given the server's root folder on the command line (`-C "Define SITE_ROOT ..."`),
and before every start and reload apachemgr writes the server's other values as defines to `apachemgr.conf` in that folder, which the config includes.
So `reload()` applies changed settings (port, document root, php.ini ...) without stopping the server.

| Define      | From                                  |
|-------------|---------------------------------------|
| SITE_ROOT   | The server's root folder, where `logs/`, `apachemgr.conf` (and on Linux `run/`) are, on the command line |
| DOC_ROOT    | The folder the server serves files from |
| SITE_PORT   | The server's port                     |
| SITE_LISTEN | Apache's Listen value, the port or the address and port, e.g. `81`, `127.0.0.1:81` or `[::1]:81` |
| SITE_NAME   | The `siteName` server setting, `localhost` by default |
| PHP_INI_DIR | The server's root if it has a `php.ini` in it, otherwise PHP-CLI's php.ini folder on Windows and the system's apache2 php.ini on Linux |
| APACHE_DIR, PHP_DIR | Windows only, the Apache and PHP folders |
| PHP_MODULE  | Linux only, the libphp module         |

A server started by one PHP-CLI process can be stopped, reloaded or checked from another, as its PID file is in its root folder.

## Ports
New servers use port 80 + id on Windows and when running as root on Linux, and 8080 + id otherwise, as only root can use ports below 1024 on Linux. A port can be given to `newServer()` or changed with `setServerListen()`.

## Server settings
Each server is saved in the `servers/<id>` setting:
- **name**, **root**, **docRoot**, **port**: set by apachemgr's methods.
- **address**: the address to listen on, null (the default) for every address.
- **siteName** (optional): the ServerName, `localhost` by default.
- **conf** (optional): a config file to use instead of the shared one, set with `setServerConf()`. It can be anywhere, the server's root folder is a good place.
  Start from a copy of the shared config, it must keep the `PidFile` line and the `Include` of `${SITE_ROOT}/apachemgr.conf`.
  `setConfDirective()` with a server id makes that copy (`<root>/httpd.conf`) and sets this the first time. Later updates to apachemgr's shared config do not reach a server with its own config.
- **defines** (optional): extra `NAME => value` defines for a custom config, these can also replace the ones above.
- **timeout** (optional): seconds to wait for the server to start and stop, 10 and 15 by default.
- **apache** (optional): an Apache binary for just this server.

Changes take effect on the next start or `reload()`. If a reload's config test fails the server keeps running as it was.

## Methods
- `newServer(documentRoot, name, serverRoot=false, port=false)`: creates a server, returns its id.
- `deleteServer(id, deleteRoot=false)`: removes a server that is not running, and optionally its root folder.
- `start(id)`, `stop(id, graceful=true)`, `restart(id)`, `reload(id)`, `stopAll()`, `test(id)`
- `isRunning(id)`, `pid(id)`, `getServerProc(id)`
- `setServerListen(id, listen)`, `setServerPort(id, port)`, `setServerDocRoot(id, folder)`, `setServerConf(id, file or false)`, `setServerPhpRoot(id, path)`, `setConfDirective(id or file, directive, value)`, `readConf(id or file)`
- `getServerRoot(id)`, `getServerDocRoot(id)`, `getServerPort(id)`, `listServers()`
- `findApache()`, `installApache()`

## Updating from 1.6.0 and older
Servers made by older versions each had their own Apache install. At startup their port and document root are read from their `conf/httpd.conf` and they run from the shared Apache install instead, their own Apache folders (`bin`, `modules` ...) can then be deleted.
