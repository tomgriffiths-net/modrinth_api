<?php
//Your Settings can be read here: settings::read('myArray/settingName') = $settingValue;
//Your Settings can be saved here: settings::set('myArray/settingName',$settingValue,$overwrite = true/false);
class modrinth_api{
    //public static function command($line):void{}//Run when base command is class name, $line is anything after base command (string). e.g. > [base command] [$line]
    public static function init():void{
        $defaultSettings = array(
            "apiUrl" => "https://api.modrinth.com/v2",
            "libraryDir" => "mcservers/library/modrinth"
        );
        foreach($defaultSettings as $settingName => $settingValue){
            settings::set($settingName,$settingValue,false);
        }
    }//Run at startup
    /**
     * Reads a path from the Modrinth API (the apiUrl setting) and returns the decoded JSON.
     *
     * @param string $uri The path after the API url, with any query string, e.g. "project/jei/version".
     * @return mixed The decoded JSON, or false if the request failed or returned nothing.
     */
    public static function apiLoad(string $uri):mixed{
        $apiUrl = settings::read('apiUrl');
        if(!is_string($apiUrl) || $apiUrl === ''){
            mklog(2, "Failed to read apiUrl setting");
            return false;
        }

        $resultJson = json::readFile(rtrim($apiUrl, '/') . '/' . ltrim($uri, '/'));

        if(empty($resultJson)){
            return false;
        }

        return $resultJson;
    }
    /**
     * Sends JSON to a path of the Modrinth API (the apiUrl setting) and returns the decoded JSON it answers with.
     *
     * @param string $uri The path after the API url, e.g. "version_files".
     * @param array $body What to send, as JSON.
     * @return mixed The decoded JSON, or false if the request failed.
     */
    public static function apiPost(string $uri, array $body):mixed{
        $response = self::request($uri, $body);
        return $response['code'] >= 200 && $response['code'] < 300 && is_array($response['json']) ? $response['json'] : false;
    }
    /**
     * Asks the Modrinth API, saying why in the log if it didn't work.
     *
     * @param array|null $body JSON to send with a POST, or null for a GET.
     * @return array ['code' => the HTTP status (0 if Modrinth couldn't be reached), 'json' => the decoded answer, or null].
     */
    private static function request(string $uri, ?array $body=null):array{
        $apiUrl = settings::read('apiUrl');
        if(!is_string($apiUrl) || $apiUrl === ''){
            mklog(2, "Failed to read apiUrl setting");
            return ['code' => 0, 'json' => null];
        }
        $url = rtrim($apiUrl, '/') . '/' . ltrim($uri, '/');
        $curl = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_USERAGENT => method_exists('downloader', 'userAgent') ? downloader::userAgent() : "PHP-CLI modrinth_api"
        ];
        if($body !== null){
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body);
            $options[CURLOPT_HTTPHEADER] = ['Content-Type: application/json', 'Expect:'];
        }
        curl_setopt_array($curl, $options);
        $answer = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if(!is_string($answer)){
            mklog(2, "Failed to reach " . $url . ": " . curl_error($curl));
            return ['code' => 0, 'json' => null];
        }
        $json = json_decode($answer, true);
        // Not found is an answer too (e.g. a file that isn't on Modrinth), anything else is logged.
        if(($code < 200 || $code >= 300) && $code !== 404){
            $why = is_array($json) && is_string($json['description'] ?? null) ? $json['description'] : substr(trim(strip_tags($answer)), 0, 200);
            mklog(2, "Modrinth answered " . $code . " to " . ($body !== null ? "POST " : "") . $url . ($why !== "" ? ": " . $why : ""));
        }
        return ['code' => $code, 'json' => $json];
    }
    /**
     * Finds the Modrinth versions files are from, by their hashes, e.g. to find out what a mod added by hand is.
     * All at once, or one at a time if Modrinth won't do them all at once.
     *
     * @param array $hashes The files' hashes.
     * @param string $algorithm sha1 or sha512.
     * @return array|false Hash => Modrinth's version object, only for the files that are on Modrinth, or false if Modrinth couldn't be asked.
     */
    public static function versionsFromHashes(array $hashes, string $algorithm="sha1"):array|false{
        $hashes = self::validHashes($hashes);
        $found = [];
        foreach(array_chunk($hashes, 500) as $chunk){
            $json = self::apiPost('version_files', ['hashes' => $chunk, 'algorithm' => $algorithm]);
            if(is_array($json)){
                $found += $json;
                continue;
            }
            foreach($chunk as $hash){
                $response = self::request('version_file/' . $hash . '?algorithm=' . rawurlencode($algorithm));
                if($response['code'] === 404){
                    continue;
                }
                if($response['code'] !== 200 || !is_array($response['json'])){
                    return false;
                }
                $found[$hash] = $response['json'];
            }
        }
        return $found;
    }
    /**
     * Finds the newest version of the projects files are from, for a loader and Minecraft version.
     * All at once, or one at a time if Modrinth won't do them all at once.
     *
     * @param array $hashes The files' hashes.
     * @param array $loaders The loaders the versions must work with, e.g. ["neoforge"].
     * @param array $gameVersions The Minecraft versions they must work with, e.g. ["1.21.1"], or [] for any.
     * @param array $versionTypes Which kinds of versions to look at: release, beta and/or alpha.
     * @param string $algorithm sha1 or sha512.
     * @return array|false Hash => the newest version object, only for files with one, or false if Modrinth couldn't be asked.
     */
    public static function latestVersionsFromHashes(array $hashes, array $loaders, array $gameVersions, array $versionTypes=["release", "beta", "alpha"], string $algorithm="sha1"):array|false{
        $hashes = self::validHashes($hashes);
        // No Minecraft versions means any.
        $filters = ['loaders' => array_values($loaders), 'version_types' => array_values($versionTypes)];
        if($gameVersions !== []){
            $filters['game_versions'] = array_values($gameVersions);
        }
        $found = [];
        foreach(array_chunk($hashes, 500) as $chunk){
            $json = self::apiPost('version_files/update', ['hashes' => $chunk, 'algorithm' => $algorithm] + $filters);
            if(is_array($json)){
                $found += $json;
                continue;
            }
            foreach($chunk as $hash){
                $response = self::request('version_file/' . $hash . '/update?algorithm=' . rawurlencode($algorithm), $filters);
                if($response['code'] === 404){
                    continue;
                }
                if($response['code'] !== 200 || !is_array($response['json'])){
                    return false;
                }
                $found[$hash] = $response['json'];
            }
        }
        return $found;
    }
    private static function validHashes(array $hashes):array{
        return array_values(array_unique(array_filter($hashes, fn($hash) => is_string($hash) && preg_match('/^[0-9a-f]+$/', $hash) === 1)));
    }
    /**
     * Gets several projects at once.
     *
     * @param array $ids Project ids or slugs.
     * @return array|false Project id => Modrinth's project object (title, slug, icon_url...), or false if Modrinth couldn't be asked.
     */
    public static function getProjects(array $ids):array|false{
        $ids = array_values(array_unique(array_filter($ids, fn($id) => self::isValidId($id) || (is_string($id) && preg_match('/^[A-Za-z0-9_.-]+$/', $id) === 1))));
        if($ids === []){
            return [];
        }
        $projects = [];
        foreach(array_chunk($ids, 100) as $chunk){
            $json = self::apiLoad('projects?ids=' . rawurlencode(json_encode($chunk)));
            if(!is_array($json) || !array_is_list($json)){
                return false;
            }
            foreach($json as $project){
                if(is_array($project) && is_string($project['id'] ?? null)){
                    $projects[$project['id']] = $project;
                }
            }
        }
        return $projects;
    }
    /**
     * Searches Modrinth for projects.
     *
     * @param string $query The text to search for, can be empty.
     * @param string|bool $catagory A category to filter by (e.g. "neoforge" or "optimization"), or false for any.
     * @param string|bool $mcVersion The Minecraft version the project must support, e.g. "1.21.1", or false for any (e.g. for Velocity plugins).
     * @param string $type The project type, e.g. "mod", "plugin", "datapack", "resourcepack".
     * @param bool $serverSide Only return projects that can run on a server.
     * @param int $limit The most results to return, 1 to 100.
     * @param int $offset How many results to skip, for getting later pages.
     * @return array|false ['results' => [...], 'total' => int] or false on failure.
     */
    public static function search(string $query, string|bool $catagory, string|bool $mcVersion, string $type, bool $serverSide, int $limit=20, int $offset=0):array|false{
        // Each inner array is OR'd together, the outer array is AND'd.
        $facets = [];
        if(is_string($catagory) && $catagory !== ''){
            $facets[] = ['categories:' . $catagory];
        }
        if(is_string($mcVersion) && $mcVersion !== ''){
            $facets[] = ['versions:' . $mcVersion];
        }
        $facets[] = ['project_type:' . $type];
        if($serverSide){
            $facets[] = ['server_side!=unsupported'];
        }

        $resultJson = self::apiLoad('search?' . http_build_query([
            'query' => $query,
            'facets' => json_encode($facets),
            'limit' => max(1, min(100, $limit)),
            'offset' => max(0, $offset)
        ], '', '&', PHP_QUERY_RFC3986));

        if(!is_array($resultJson) || !isset($resultJson['hits']) || !is_array($resultJson['hits'])){
            return false;
        }

        $return = array();
        $return['results'] = array();
        $varnames = array('project_id','title','icon_url','slug','author','downloads','description','date_modified');
        foreach($resultJson['hits'] as $hit){
            if(!is_array($hit)){
                continue;
            }
            $hitinfo = array();
            foreach($varnames as $varname){
                $hitinfo[$varname] = $hit[$varname] ?? null;
            }
            $return['results'][] = $hitinfo;
        }

        $return['total'] = $resultJson['total_hits'] ?? count($return['results']);

        return $return;
    }
    public static function setSetting(string $settingName, mixed $settingValue, bool $overwrite):bool{
        return settings::set($settingName,$settingValue,$overwrite);
    }
    /**
     * Downloads a version's main file and the main files of everything it requires.
     * Optional, embedded and incompatible dependencies are not downloaded.
     *
     * @param string $projectId The project ID or slug.
     * @param string $versionId The version ID or version number.
     * @param string|bool $mcVersion The Minecraft version used to pick dependency versions, or false for any.
     * @param string|bool $loader The loader used to pick dependency versions, or false for any.
     * @return array|false A list of ['file','type','url','projectId','versionId'], the requested version first, or false on failure.
     */
    public static function downloadFile(string $projectId, string $versionId, string|bool $mcVersion, string|bool $loader):array|false{
        $json = self::apiLoad('project/' . rawurlencode($projectId) . '/version/' . rawurlencode($versionId));
        if(!is_array($json)){
            mklog(2, "Failed to get version $versionId of project $projectId");
            return false;
        }

        $done = [];
        $return = [];
        if(!self::downloadVersion($json, $mcVersion, $loader, $done, $return)){
            return false;
        }

        // Keep the IDs the caller gave for the requested version.
        $return[0]['projectId'] = $projectId;
        $return[0]['versionId'] = $versionId;

        return $return;
    }
    /**
     * Gets the newest version of a project.
     *
     * @return string|false The version ID, or false if there is no matching version.
     */
    public static function getProjectLatestVersion(string $projectId, string|bool $mcVersion = false, string|bool $loader = false):string|false{
        $json = self::listProjectVersions($projectId, $mcVersion, $loader, false);
        if(!is_array($json) || empty($json)){
            return false;
        }

        // Modrinth lists the newest first, but sort anyway so it doesn't rely on that.
        usort($json, function($a, $b){
            return strcmp($b['date_published'] ?? '', $a['date_published'] ?? '');
        });

        if(isset($json[0]['id']) && is_string($json[0]['id'])){
            return $json[0]['id'];
        }
        return false;
    }
    /**
     * Lists a project's versions, as Modrinth's version objects.
     *
     * @param string $projectId The project ID or slug.
     * @param string|bool $mcVersion Only versions for this Minecraft version, or false for any.
     * @param string|bool $loader Only versions for this loader, or false for any.
     * @param bool $changelogs Include each version's changelog, which is most of the size of the response.
     * @return array|false The list of versions, or false on failure.
     */
    public static function listProjectVersions(string $projectId, string|bool $mcVersion = false, string|bool $loader = false, bool $changelogs = true):array|false{
        $query = [];
        if(is_string($mcVersion)){
            $query['game_versions'] = json_encode([$mcVersion]);
        }
        if(is_string($loader)){
            $query['loaders'] = json_encode([$loader]);
        }
        if(!$changelogs){
            $query['include_changelog'] = 'false';
        }

        $path = 'project/' . rawurlencode($projectId) . '/version';
        if(!empty($query)){
            $path .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $json = self::apiLoad($path);
        if(!is_array($json) || !array_is_list($json)){
            return false;
        }

        return $json;
    }
    /**
     * Finds the Minecraft versions that every project in a list has a version for, highest first.
     * Only full releases are counted, e.g. "1.21.1" or "26.1", not snapshots or pre-releases.
     *
     * @param array $projects Project IDs or slugs, e.g. ['create', 'jei'].
     * @param string|bool $loader Only count versions for this loader, e.g. "neoforge", or false for any.
     * @return array|false The shared Minecraft versions (empty if there are none), or false if a project could not be read.
     */
    public static function commonGameVersions(array $projects, string|bool $loader = false):array|false{
        $common = null;

        foreach($projects as $project){
            if(!is_string($project) || $project === ''){
                mklog(2, "Invalid project in list");
                return false;
            }

            $versions = self::listProjectVersions($project, false, $loader, false);
            if($versions === false){
                mklog(2, "Failed to get versions of project $project");
                return false;
            }

            $gameVersions = [];
            foreach($versions as $version){
                foreach($version['game_versions'] ?? [] as $gameVersion){
                    if(is_string($gameVersion) && preg_match('/^\d+\.\d+(\.\d+)?$/', $gameVersion) === 1){
                        $gameVersions[$gameVersion] = true;
                    }
                }
            }

            $common = ($common === null) ? $gameVersions : array_intersect_key($common, $gameVersions);

            if(empty($common)){
                return [];
            }
        }

        if($common === null){
            return [];
        }

        $common = array_map('strval', array_keys($common));
        usort($common, 'version_compare');

        return array_reverse($common);
    }
    /**
     * Finds the highest Minecraft version that every project in a list has a version for.
     *
     * @param array $projects Project IDs or slugs, e.g. ['create', 'jei'].
     * @param string|bool $loader Only count versions for this loader, e.g. "neoforge", or false for any.
     * @return string|false The version, e.g. "1.21.1", or false if there isn't one or a project could not be read.
     */
    public static function highestCommonVersion(array $projects, string|bool $loader = false):string|false{
        $common = self::commonGameVersions($projects, $loader);
        if(!is_array($common) || empty($common)){
            return false;
        }
        return $common[0];
    }

    /**
     * Downloads the main file of a version, then everything it requires.
     *
     * @param array $json The version object.
     * @param array $done Project IDs already handled, so shared and circular dependencies are only done once.
     * @param array $return The list of downloaded files to add to.
     */
    private static function downloadVersion(array $json, string|bool $mcVersion, string|bool $loader, array &$done, array &$return):bool{
        $projectId = $json['project_id'] ?? null;
        $versionId = $json['id'] ?? null;
        if(!self::isValidId($projectId) || !self::isValidId($versionId)){
            mklog(2, "The version information has an invalid project or version ID");
            return false;
        }
        $done[$projectId] = true;

        $localPath = self::libraryPath('project', $projectId, 'version', $versionId);
        if($localPath === null){
            return false;
        }

        json::writeFile($localPath . ".json", $json, true);

        $file = self::primaryFile($json);
        if($file === null){
            mklog(2, "Version $versionId of project $projectId has no files");
            return false;
        }

        $fileName = basename(str_replace('\\', '/', $file['filename'] ?? ''));
        if($fileName === '' || $fileName === '.' || $fileName === '..' || !isset($file['url']) || !is_string($file['url'])){
            mklog(2, "Version $versionId of project $projectId has an invalid file");
            return false;
        }

        $primaryFile = $localPath . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR . $fileName;

        if(is_file($primaryFile) && !self::checkHash($primaryFile, $file)){
            mklog(1, "Downloading $fileName again as the existing file is damaged");
            if(!@unlink($primaryFile)){
                mklog(2, "Failed to delete damaged file $primaryFile");
                return false;
            }
        }

        if(!is_file($primaryFile)){
            if(!downloader::downloadFile($file['url'], $primaryFile)){
                return false;
            }
            if(!self::checkHash($primaryFile, $file)){
                mklog(2, "The downloaded file $fileName does not match the hash Modrinth gave, deleting it");
                @unlink($primaryFile);
                return false;
            }
        }

        $types = self::projectTypes($versionId);
        if($types === null){
            return false;
        }

        $return[] = array(
            'file' => $primaryFile,
            'type' => $types[0],
            'types' => $types, // All of them, e.g. ["mod", "plugin"] for a version that is both

            'url' => $file['url'],
            'projectId' => $projectId,
            'versionId' => $versionId
        );

        foreach($json['dependencies'] ?? [] as $dependency){
            if(!is_array($dependency) || ($dependency['dependency_type'] ?? '') !== 'required'){
                continue;
            }

            $depProject = $dependency['project_id'] ?? null;
            $depVersion = $dependency['version_id'] ?? null;

            if(is_string($depProject) && isset($done[$depProject])){
                continue;
            }

            if(self::isValidId($depVersion)){
                // A specific version is required.
                $depJson = self::apiLoad('version/' . $depVersion);
            }
            elseif(self::isValidId($depProject)){
                $latest = self::getProjectLatestVersion($depProject, $mcVersion, $loader);
                if($latest === false){
                    mklog(2, "No version of required project $depProject was found for " . (is_string($mcVersion) ? $mcVersion : "any version") . " " . (is_string($loader) ? $loader : ""));
                    return false;
                }
                $depJson = self::apiLoad('project/' . $depProject . '/version/' . $latest);
            }
            else{
                mklog(2, "Project $projectId requires a file that is not on Modrinth: " . ($dependency['file_name'] ?? 'unknown'));
                return false;
            }

            if(!is_array($depJson)){
                mklog(2, "Failed to get a required dependency of project $projectId");
                return false;
            }

            // Found through version_id, so the project might already have been done.
            if(isset($depJson['project_id']) && is_string($depJson['project_id']) && isset($done[$depJson['project_id']])){
                continue;
            }

            if(!self::downloadVersion($depJson, $mcVersion, $loader, $done, $return)){
                return false;
            }
        }

        return true;
    }
    /**
     * The file marked primary, or the first file when none is marked, as Modrinth says to do.
     */
    private static function primaryFile(array $json):?array{
        $files = $json['files'] ?? [];
        if(!is_array($files) || empty($files)){
            return null;
        }
        foreach($files as $file){
            if(is_array($file) && ($file['primary'] ?? false) === true){
                return $file;
            }
        }
        $first = reset($files);
        return is_array($first) ? $first : null;
    }
    /**
     * Checks a file against the sha512 (or sha1) hash Modrinth gives for it.
     */
    private static function checkHash(string $path, array $file):bool{
        foreach(['sha512', 'sha1'] as $algo){
            $expected = $file['hashes'][$algo] ?? null;
            if(is_string($expected) && $expected !== ''){
                $actual = @hash_file($algo, $path);
                return is_string($actual) && hash_equals(strtolower($expected), $actual);
            }
        }
        mklog(1, "No hash given for " . basename($path) . ", it could not be checked");
        return true;
    }
    /**
     * Gets a version's project type, e.g. "mod", "plugin" or "datapack", from version 3 of the API,
     * which tells plugins apart from mods where version 2 does not.
     */
    private static function projectTypes(string $versionId):?array{
        $apiUrl = settings::read('apiUrl');
        if(!is_string($apiUrl) || preg_match('#/v2/?$#', $apiUrl) !== 1){
            mklog(2, "Cannot work out the version 3 API url from the apiUrl setting");
            return null;
        }

        $json = json::readFile(preg_replace('#/v2/?$#', '/v3', $apiUrl) . '/version/' . $versionId);
        $types = is_array($json['project_types'] ?? null) ? array_values(array_filter($json['project_types'], 'is_string')) : [];
        if($types === []){
            mklog(2, "Failed to get the project type of version $versionId");
            return null;
        }
        return $types;
    }
    /**
     * Modrinth IDs are base62, e.g. "AANobbMI". Checking them keeps them safe to use in URLs and file names.
     */
    private static function isValidId(mixed $id):bool{
        return is_string($id) && preg_match('/^[A-Za-z0-9]+$/', $id) === 1;
    }
    private static function libraryPath(string ...$parts):?string{
        $libraryDir = settings::read("libraryDir");
        if(!is_string($libraryDir) || $libraryDir === ''){
            mklog(2, "Failed to read libraryDir setting");
            return null;
        }

        // A setting saved with Windows backslashes, which Linux would treat as part of the file name.
        if(PHP_OS_FAMILY !== 'Windows'){
            $libraryDir = str_replace('\\', '/', $libraryDir);
        }

        return rtrim($libraryDir, '\\/') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
    }
}
