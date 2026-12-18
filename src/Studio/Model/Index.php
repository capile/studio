<?php
/**
 * Studio Index
 * 
 * PHP version 8.3+
 *
 * @package   capile/studio
 * @author    Tecnodesign <ti@tecnodz.com>
 * @license   GNU General Public License v3.0
 * @link      https://tecnodz.com
 */
declare(strict_types=1);
namespace Studio\Model;

use Studio as S;
use Studio\Api;
use Studio\App;
use Studio\Cache;
use Studio\Git;
use Studio\Model;
use Studio\Model\Migration;
use Studio\Model\Apis;
use Studio\Query;
use Studio\Schema;
use Studio\Studio;
use Studio\Yaml;
use Studio\Exception\AppException;
use Exception;

class Index extends Model
{
    public static 
        $schema,
        $interfaces,
        $pathSeparator='/',
        $pidKey='studio/index';
    protected $interface, $id, $summary, $indexed, $created, $updated, $IndexText, $IndexDate, $IndexBool, $IndexNumber, $IndexBlob, $IndexInterfaces;

    /**
     * Verifies if the Studio\\Model $M, from $interface is indexed and newer than the index
     * If not, schedule a reindex
     */
    public static function check($M, $interface, $updated='updated')
    {
        if(!($id = implode('-', $M->getPk(true)))) return;
        try {
            $lmod = null;
            if($updated && ($lmod = $M->$updated)) $lmod = S::strtotime($lmod);
            if(!static::checkConnection()) return false;
            if(!($I=static::find(['interface'=>$interface, 'id'=>$id],1,['indexed'])) || ($lmod && S::strtotime($I->updated)<$lmod)) {
                App::afterRun(array(
                    'callback'=>array(get_called_class(), 'reindex'),
                ));
            }
        } catch(Exception $e) {
            S::log('[ERROR] '.$e->getMessage()."\n$e");
        }
    }

    public static function reindex(array $q=[], $noCli=null)
    {
        // studio indexing
        if(!static::checkConnection()) return;
        $index = [];
        $indexApi = Studio::config('enable_api_index');
        $indexFiles = ($indexApi && Studio::config('enable_api_content'));
        if(!$noCli && App::request('shell') && ($a = App::request('argv'))) {
            $q = [];
            $p = $m = null;
            foreach($a as $i=>$o) {
                if(substr($o, 0, 1)==='-') {
                    if(preg_match('/^-(v+)$/', $o, $m)) {
                        S::$log = strlen($m[1]);
                    } else  if(substr($o, 1, 1)==='q') {
                        S::$log = 0;
                    } else if($o==='-a' || $o==='--api') {
                        $indexFiles = false;
                    } else if($o==='-d' || $o==='--dir') {
                        $indexApi = false;
                    } else if(preg_match('/^-m([0-9]+)$/', $o, $m)) {
                        S::tune(null, (int)$m[1], (int)$m[1]);
                    } else if(preg_match('/^-p=([a-z0-9]+)$/', $o, $m)) {
                        static::$pidKey = 'studio/'.$m[1];
                    }
                } else if($p=strpos($o, '=')) {
                    $q[substr($o, 0, $p)] = substr($o, $p);
                } else {
                    $q['id'][] = $o;
                }
                unset($a[$i], $i, $o, $p, $m);
            }
        }
        if($p=Cache::get(static::$pidKey)) {
            S::log('[WARNING] Another process is indexing (for '.substr((string)(S_TIME - $p), 0, 5).'s), please wait.');
            return;
        }
        Cache::set(static::$pidKey, S_TIME, 60);
        if($q) {
            $index = Apis::find($q,null,null,false);
            if(!$index) $index = [];
        }

        if($indexApi) {
            if(!$q) {
                $index = static::$interfaces;
                if(!$index) {
                    $index = Apis::find(['index_interval>'=>0],null,null,false);
                    if(!$index) $index = [];
                }
            }

            if(S::$log) {
                S::log('[INFO] Indexing APIs: '.implode(', ', $index));
            }

            $q=null;
            foreach($index as $a) {
                $ref = null;
                if(is_string($a)) {
                    $ref = $a;
                    $a = Api::find($a, false);
                    if(!$a) continue;
                }
                static::indexInterface($a, $ref);
            }
        }

        if($indexFiles) {
            $files = [];
            $ds = [];
            if(file_exists(S_REPO_ROOT) && ($repos=App::config('studio', 'web-repos'))) {
                foreach($repos as $repo) {
                    $n = $repo['id'];
                    $d = S_REPO_ROOT.'/'.$n;
                    if(!is_dir($d)) {
                        S::log('[INFO] Creating content repository for '.$n.' at '.$d);
                        @mkdir($d, 0777, true);
                    }
                    if(is_dir($d)) {
                        if(isset($repo['src']) && $repo['src'] && isset($repo['sync']) && $repo['sync']) {
                            $G = new Git();
                            if(!is_dir($d.'/.git')) {
                                $G->clone($repo['src'], $d);
                            } else {
                                // $G->pull/push/commit
                            }
                        }
                        if(isset($repo['mount-src']) && $repo['mount-src']) {
                            $m = preg_replace('/^[^\:]+\:/', '', $repo['mount-src']);
                            if($m=='.' || $m=='/') $m = null;
                            else if(!is_dir($d=$d.'/'.$m)) continue;
                        }

                        $files[] = ['file'=>$d, 'model'=>Studio::class, 'url'=>(isset($repo['mount'])) ?$repo['mount'] :null, 'src'=>$repo['id'].':'];
                        $ds[] = $d;
                    }
                    Cache::set(static::$pidKey, S_TIME, 60);
                }
            }
            if(file_exists(S_DOCUMENT_ROOT) && is_dir(S_DOCUMENT_ROOT)) {
                $files[] = ['file'=>S_DOCUMENT_ROOT, 'model'=>Studio::class, 'url'=>null, 'src'=>null];
                $ds[] = S_DOCUMENT_ROOT;
            }

            if($ds) {
                if(S::$log) S::log('[INFO] Indexing folders for CMS content: '.implode(', ', $ds));
                unset($ds);

                while($a=array_shift($files)) {
                    if(!method_exists($a['model'], 'fromFile')) continue;
                    $cn = $a['model'];
                    if(is_dir($a['file'])) {
                        $h = opendir($a['file']);
                        while (($f = readdir($h)) !== false) {
                            if($f==='.' || $f==='..') continue;
                            try {
                                $file = $a['file'].'/'.$f;
                                if(S::$log) S::log('[INFO] Indexing '.$file.' as '.$cn);
                                if($M=$cn::fromFile($file, $a)) {
                                    if(!is_array($M)) $M = [$M];
                                    foreach($M as $i=>$o) {
                                        $o->save();
                                        self::indexModel($o);
                                        unset($M[$i], $i, $o);
                                    }
                                    unset($M);
                                }
                            } catch(Exception $e) {
                                S::log('[WARNING] Could not index '.$file.': '.var_export($M, true).': '.$e->getMessage()."\nexiting...");
                                break;
                            }
                        }
                        Cache::set(static::$pidKey, S_TIME, 60);
                    }
                }

            }
        }

        Cache::delete(static::$pidKey);
        return true;
    }

    public static function indexModel($M, $api=null, $indexProperties=null)
    {
        static $apiIndex=[];

        if(!$api && !($api=$M::$schema->_indexId)) return;
        if(!isset($apiIndex[$api])) {
            $I = Apis::find(['id'=>$api],1,['id']);
            if(!$I) {
                $I = new Apis([
                    'id' => $api,
                    'title' => $M::label(),
                    'model' => $M::$schema->className,
                    'indexed' => S_TIMESTAMP,
                ], true, true);
            } else {
                $I->indexed = S_TIMESTAMP;
                $I->save();
            }
            unset($I);
            $apiIndex[$api] = true;
        }

        //$indexProperties not implemented yet
        return self::replace([
            'interface'=>$api,
            'id'=>$M->getPk(),
            'summary'=>(string) $M,
            'indexed'=>S_TIMESTAMP,
        ]);
    }

    public static function indexInterface(array|Apis $a, $icn=null, $scope='preview', $keyFormat=false, $valueFormat=false, $serialize=false): void
    {
        $renewCache = (Cache::get(static::$pidKey)==S_TIME);
        $q = null;
        if(isset($a['search']) && $a['search']) {
            $q = $a['search'];
        }
        $II = null;
        if(is_object($a)) {
            $II = $a;
            $id = $a->id;
            $cn = $a->model();
        } else if(isset($a['model'])) {
            $id = $a['interface'];
            $cn = $a['model'];
        } else {
            $cn = null;
            $id = null;
        }

        if(!$cn || !$id) return;
        $t0 = microtime(true);

        if(isset($a['schema_data']) && $a['schema_data'] && property_exists($cn, 'schema')) {
            $d = $a['schema_data'];
            if(is_string($d)) $d = S::unserialize($d, 'json');
            if($d) $cn::$schema->batchSet($d);
            unset($d);
        }

        if(S::$log>0) S::log('[INFO] Indexing: '.$id.' (time: '.S::number($t0-S_TIME, 5).', mem: '.S::bytes(memory_get_peak_usage(true)).')');

        if(!$II) $II = Apis::find(['id'=>$id],1);
        $lmod = null;

        if(!$II || !$II->indexed) {
            $II = Apis::replace([
                'id'=>$id,
                'title'=>(isset($a['label'])) ?$a['label'] :$cn::label(),
                'model'=>$cn,
                'credential'=>(isset($a['auth'])) ?S::serialize($a['auth'], 'json') :S::serialize(Api::$authDefault),
                'indexed'=>S_TIMESTAMP,
            ], null, null, true);
            if(!$II) return;
        } else {
            $lmod = S::strtotime($II->indexed);
            $II->indexed = S_TIMESTAMP;
            $II->save();
        }

        $q = ($q) ?['where'=>$q] :[];
        $scope = null;
        if(isset($a['options']['scope'])) {
            $cn::$schema->scope += $a['options']['scope'];
        }

        if(isset($cn::$schema->scope['index'])) $scope = 'index';
        else if(isset($cn::$schema->scope['preview'])) $scope = 'preview';

        if($scope) $q['scope'] = $scope;

        if(isset($a['options']['group-by'])) {
            $q['groupBy'] = $a['options']['group-by'];
        }
        if($renewCache) Cache::set(static::$pidKey, S_TIME, 60);

        $count = null;
        $conn = (isset($a['connection'])) ?$a['connection'] :null;
        $connO = [];
        if(is_string($conn) && preg_match('@^([^\:]+\://[^\#]+)#(.+)$@', $conn, $m)) {
            $conn = $m[1];
            parse_str($m[2], $connO);
        }
        $R = $cn::query($q, $conn);
        if($connO) {
            foreach($connO as $i=>$o) {
                $R->config($i, $o);
                unset($connO[$i], $i, $o);
            }
        }
        $indexQuery = null;
        $indexCleanup = true;
        if(method_exists($R, 'config')) {
            $indexQuery = $R->config('indexQuery');
            $indexCleanup = $R->config('indexCleanup');
            if(is_null($indexCleanup)) $indexCleanup = true;
        }
        if($indexQuery) {
            if(is_string($indexQuery)) $indexQuery = S::extractValue($cn::$schema, $indexQuery);
            if(is_array($indexQuery)) {
                $R->filter($indexQuery);
            }
        }
        if($scope && is_string($scope)) {
            $pscope = $cn::columns($scope, null, 3, true);
        } else {
            $pscope = $scope;
        }
        $continue = true;

        if($R) {
            $configurable = method_exists($R, 'config');
            $countable = ($configurable) ?$R->config('countable') :true;
            $count = ($countable) ?$R->count() :10000;
            if(!$count) $count = 10000;
            $limit = $cn::$queryBatchLimit;
            $offset = 0;
            $fn_created = $fn_updated = null;
            if(isset($cn::$schema->actAs['before-update']['timestampable'])) $fn_updated=$cn::$schema->actAs['before-update']['timestampable'];
            else if(isset($a['options']['last-modified'])) $fn_updated = [$a['options']['last-modified']];
            if(isset($cn::$schema->actAs['before-insert']['timestampable'])) {
                $fn_created = ($fn_updated) ?array_diff($cn::$schema->actAs['before-insert']['timestampable'], $fn_updated) :$cn::$schema->actAs['before-insert']['timestampable'];
            }

            if(!$limit) $limit = 1000;
            $pkid = $cn::pk();
            $ppk = ['id', 'uid', 'uuid'];
            while($continue && $count > $offset) {
                if($renewCache) Cache::set(static::$pidKey, S_TIME, 60);
                if($offset!==0 || $count===0 || !($L=$R->response())) {
                    $L = $R->fetch($offset, $limit);
                }
                if(!$L) break;

                foreach($L as $i=>$o) {
                    $offset++;
                    try {
                        if(is_array($o)) {
                            $o = new $cn($o);
                        }
                        if(!$pkid) {
                            foreach($ppk as $pkid) {
                                if($pk=$o->$pkid) {
                                    break;
                                }
                                $pkk = strtoupper($pkid);
                                if($pk=$o->$pkid) {
                                    break;
                                }
                                $pkid = null;
                            }
                        } else if($pkid && is_string($pkid)) {
                            $pk = $o->$pkid;
                        } else {
                            $pk = $o->getPk();
                        }
                        if(is_null($pk) || $pk==='' || $pk===false) {
                            throw new AppException('No primary key to index.');
                        }
                        $b = ['interface'=>$id,'id'=>$pk];
                        $d = [
                            'interface'=>$id,
                            'id'=>$pk,
                            'summary'=>(string) $o,
                            'indexed'=>S_TIMESTAMP,
                            'IndexBlob'=>[],
                            'IndexBool'=>[],
                            'IndexDate'=>[],
                            'IndexNumber'=>[],
                            'IndexText'=>[],
                        ];
                        if($fn_updated) {
                            $o->refresh($fn_updated);
                            $cmod = null;
                            foreach($fn_updated as $fn) {
                                if(($dt=$o->$fn) && ($cmod=S::strtotime($dt))) {
                                    $d['updated'] = $dt;
                                    $d['__skip_timestamp_updated'] = true;
                                    break;
                                }
                            }
                            if($cmod && $lmod && $cmod<$lmod && ($I=static::find($b,1))) {
                                $I->__skip_timestamp_updated = true;
                                $I['indexed'] = S_TIMESTAMP;
                                $I->save();
                                unset($I);
                                continue;
                            }
                        }
                        if($fn_created) {
                            $o->refresh($fn_created);
                            foreach($fn_created as $fn) {
                                if(($dt=$o->$fn) && S::strtotime($dt)) {
                                    $d['created'] = $dt;
                                    $d['__skip_timestamp_created'] = true;
                                    break;
                                }
                            }
                        }
                        $P = [];
                        if(!$o->runEvent('index')) {
                            if(method_exists($R, 'config') && $R->config('indexStopOnError')) {
                                $continue = false;
                                break;
                            } else {
                                continue;
                            }
                        }
                        if($preview=$o->asArray($pscope, $keyFormat, $valueFormat, $serialize)) {
                            foreach($preview as $n=>$v) {
                                if(!S::isempty($n)) {
                                    self::propToRel($v, $n, (isset($o::$schema->properties[$n])) ?$o::$schema->properties[$n] :null, $d, $b);
                                }
                            }
                        }
                        static::replace($d);
                        unset($P);
                    } catch (Exception $e) {
                        S::log('[ERROR] There were a few problems while indexing '.$cn.': '.$e->getMessage());
                    }
                }
                if($configurable && !$R->config('enableOffset')) {
                    break;
                }
                if(S::$log > 0 && $count > $offset) S::log('[INFO] Ongoing index offset for '.$cn.': '.$offset.' / '.$count);
            }
            unset($R, $L);
        }

        if(method_exists($cn, 'studioIndex')) {
            if($renewCache) Cache::set(static::$pidKey, S_TIME, 60);
            $cn::studioIndex($a, $icn, $pscope, $keyFormat, $valueFormat, $serialize);
        }

        $total = $offset;

        if($indexCleanup && $total && $lmod && ($R=static::find(['interface'=>$id, 'indexed<'=>preg_replace('/\.[0-9]+$/', '', S_TIMESTAMP)])) && $R->count()>0) {
            if($renewCache) Cache::set(static::$pidKey, S_TIME, 60);
            $count = $R->count();
            $total += $count;
            if(!isset($limit)) $limit = $cn::$queryBatchLimit;
            if(!$limit) $limit = 500;
            $offset = 0;
            if(S::$log>0) S::log('[INFO] Cleaning up '.$count.' stale indexed records on '.$id);
            while($count > $offset) {
                $L = $R->getItem($offset, $limit);
                if($renewCache) Cache::set(static::$pidKey, S_TIME, 60);
                if(!$L) break;
                foreach($L as $o) {
                    $offset++;
                    $o->delete(true);
                }
            }
        }
        if(S::$log>0) S::log('[INFO] Indexed '.$total.' '.$cn.' in '.S::number(microtime(true)-$t0, 5).'s (mem: '.S::bytes(memory_get_peak_usage(true)).')');
    }

    public function getSource($format='array', $sort=null)
    {
        $r = [];
        foreach(self::$schema->relations as $rn=>$rd) {
            if(substr($rn, 0, 5)!=='Index') continue;
            $R = null;
            if(isset($this->$rn)) $R = $this->$rn;
            else $R = $this->getRelation($rn, null, null, false);
            if($R && is_object($R)) $R = $R->getItems();
            if($R) {
                foreach($R as $i=>$o) {
                    if(!$o->isDeleted()) {
                        self::expandValues($o->name, $o->value, $r);
                    }
                    unset($i, $o);
                }
            }
            unset($R, $rn, $rd);
        }

        if($sort) ksort($r);

        return ($format=='json') ?S::serialize($r, 'json') :$r;
    }

    public static function expandValues($name, $value, array &$r=[])
    {
        if(strpos($name, self::$pathSeparator)!==false) {
            list($pre, $name) = explode(self::$pathSeparator, $name, 2);
            if(is_numeric($pre) && (int)$pre==$pre) $pre = (int) $pre;
            if(!isset($r[$pre])) $r[$pre] = [];
            return self::expandValues($name, $value, $r[$pre]);
        } else {
            $r[$name] = $value;
        }

        return $r;
    }

    public static function propToRel(mixed $value, string $name, array|Schema|null $schema, array &$output=[], array $base=[]): ?array
    {
        static $map = ['string'=>'text', 'int64'=>'number', 'int'=>'number', 'float'=>'number', 'decimal'=>'number', 'char'=>'text', 'varchar'=>'text', 'nvarchar'=>'text', 'bit'=>'bool', 'boolean'=>'bool'];
        static $skip = ['_new', '_original', '_update', '_delete', '_relation', '_query', '_connected', '_p', '_forms'];

        if(in_array($name, $skip)) return $output;
        if($schema && isset($schema['format'])) {
            $type = $schema['format'];
        } else if($schema && isset($schema['type'])) {
            $type = $schema['type'];
        } else {
            $type = 'text';
        }
        if(is_array($value)) {
            $subs = ($schema && $type=='object' && isset($schema->properties)) ?$schema->properties :null;
            $fd = (!$subs && $schema && $type=='array' && isset($schema['items'])) ?$schema['items'] :null;
            foreach($value as $k=>$v) {
                if($subs) {
                    $fd = (isset($subs[$k])) ?$subs[$k] :null;
                } else if(!$fd && is_array($v)) {
                    $fd = ['type'=>'object'];
                }
                self::propToRel($v, $name.self::$pathSeparator.$k, $fd, $output, $base);
            }
            return $output;
        }

        if(isset($map[$type])) $type = $map[$type];
        else if($type=='text' && is_string($value) && strlen($value)>2000) $type='blob';
        else if(substr($type, 0, 4)=='date') $type='date';
        else if((is_int($value) || is_float($value)) && strlen((string)$value)<20) $type = 'number';
        else if(is_bool($value)) $type = 'bool';

        $rel = 'Index'.ucwords($type);
        if(!isset(static::$schema->relations[$rel])) $rel = 'IndexText';
        $output[$rel][] = $base + ['name'=>$name, 'value'=>$value];

        return $output;
    }

    public function expandProperties($arr, $prefix=null)
    {
        if(is_array($arr)) {
            $r = [];
            foreach($arr as $k=>$v) {
                $n = ($prefix) ?$prefix.self::$pathSeparator.$k :$k;
                if(is_array($v)) $r += self::expandProperties($v, $n);
                else $r[$n] = $v;
            }

            return $r;
        } else {
            return $arr;
        }
    }


    public static function checkConnection($conn=null)
    {
        if(!$conn) {
            $conn = static::$schema->database;
        }
        if(!($db=Query::database($conn))) {
            if(is_string(Studio::$index) && ($db=Query::database(Studio::$index))) {
                S::$database[$conn] = $db;
            } else {
                S::log('[WARNING] Index database is not available. '.$conn);
                return false;
            }
        }
        // check studio and index database, and create tables if required
        $check = Studio::enabledModels();
        if($check) $check = array_flip($check);
        if(file_exists($f=S_VAR.'/deploy/models.yml') && ($models=Yaml::loadFile($f))) $check += $models;
        $H = [];
        $T = [];
        $load = [];
        foreach($check as $cn => $ref) {
            if(!class_exists($cn) || !is_a($cn, 'Studio\\Model', true) || $cn::$schema->type==='view') continue;
            $dbn = $cn::$schema->database;
            if(!($cdb=Query::database($dbn))) continue;
            if(!isset($H[$dbn])) $H[$dbn] = $cn::queryHandler();
            if(!isset($T[$dbn])) {
                $T[$dbn] = [];
                foreach($H[$dbn]->getTables($dbn) as $t) {
                    if(is_array($t)) $t = $t['table_name'];
                    $T[$dbn][$t] = $t;
                }
            }
            if(!isset($T[$dbn][$cn::$schema->tableName])) {
                if(S::$log>0) S::log('[INFO] Creating table '.$dbn.'.'.$cn::$schema->tableName);
                try {
                    $H[$dbn]->create($cn::$schema);
                    if(isset(Migration::$tables[$cn::$schema->tableName])) {
                        foreach(Migration::$tables[$cn::$schema->tableName] as $t=>$to) {
                            if(isset($T[$dbn][$t]) && isset($to['sql'])) {
                                $H[$dbn]->exec($to['sql']);
                            }
                        }
                    }
                    if(is_string($ref) && $ref) {
                        $load[$cn] = $ref;
                    } else if(file_exists($f=S_VAR.'/deploy/data/'.str_replace('\\', '_', $cn).'.yml') || file_exists($f=S_ROOT.'/data/deploy/data/'.str_replace('\\', '_', $cn).'.yml')) {
                        $load[$cn] = $f;
                    }
                } catch(Exception $e) {
                    S::log('[WARNING] Error while creating table: '.$e->getMessage(), $H[$dbn]->lastQuery());
                }
            }
            if(isset($cn::$schema->actAs['after-insert']['versionable']) && !isset($T[$dbn][$cn::$schema->tableName.'_version'])) {
                $cn::$schema->tableName .= '_version';
                if(S::$log>0) S::log('[INFO] Creating table '.$dbn.'.'.$cn::$schema->tableName);
                $cn::$schema->properties['version']->primary = true;
                $idx = [];
                foreach($cn::$schema->properties as $fn=>$fd) {
                    if($fd->index) {
                        $idx[$fn] = $fd->index;
                        $fd->index = null;
                    }
                    unset($fn, $fd);
                }
                $rel = $cn::$schema->relations;
                $cn::$schema->relations = null;
                try {
                    $H[$dbn]->create($cn::$schema);
                    if(isset(Migration::$tables[$cn::$schema->tableName])) {
                        foreach(Migration::$tables[$cn::$schema->tableName] as $t=>$to) {
                            if(isset($T[$dbn][$t]) && isset($to['sql'])) {
                                $H[$dbn]->exec($to['sql']);
                            }
                        }
                    }
                } catch(Exception $e) {
                    S::log('[WARNING] Error while creating table: '.$e->getMessage(), $H[$dbn]->lastQuery());
                }
                $cn::$schema->tableName = substr($cn::$schema->tableName, 0, strlen($cn::$schema->tableName) - 8);
                $cn::$schema->properties['version']->primary = null;
                foreach($idx as $fn=>$fd) {
                    $cn::$schema->properties[$fn]->index = $fd;
                    unset($idx[$fn], $fn, $fd);
                }
                $cn::$schema->relations = $rel;
                unset($rel, $idx);
            }
        }
        foreach($load as $cn=>$f) {
            if($D = Yaml::loadFile($f)) {
                Query::import($D);
            }
            unset($D, $f);
        }
        if(file_exists($f=S_VAR.'/deploy/views.yml') && ($views=Yaml::loadFile($f))) {
            foreach($views as $cn => $def) {
                if(!class_exists($cn) || !is_a($cn, 'Studio\\Model', true)) continue;
                if(!is_string($def) || stripos($def, 'select ')===false) $def = $cn::$schema->view;
                if(!$def || !is_string($def)) continue;
                $dbn = $cn::$schema->database;
                if(!($cdb=Query::database($dbn))) continue;
                if(!isset($H[$dbn])) $H[$dbn] = $cn::queryHandler();
                if(!isset($T[$dbn])) {
                    $T[$dbn] = [];
                    foreach($H[$dbn]->getTables($dbn) as $t) {
                        if(is_array($t)) $t = $t['table_name'];
                        $T[$dbn][$t] = $t;
                    }
                }
                if(!isset($T[$dbn][$cn::$schema->tableName])) {
                    if(S::$log>0) S::log('[INFO] Creating view '.$dbn.'.'.$cn::$schema->tableName);
                    $sql = 'create view '.$cn::$schema->tableName.' as '.$def;
                    var_export($H[$dbn]->run($sql));
                }
            }
        }

        return $db;
    }

    public static function prepareApi($a)
    {
        if(isset($a['_indexApiOptions']['model']) && is_string($M=$a['_indexApiOptions']['model'])) {
            if(is_a($M, 'Studio\\Model', true)) {
                if(isset($M::$schema->scope['review']) && is_array($M::$schema->scope['review'])) {
                    $pk = ['interface','id'];
                    if(!isset($a['options']['group-by'])) $a['options']['group-by'] = $pk;
                    $a['options']['scope']['review'] = [];
                    foreach($M::$schema->scope['review'] as $label=>$fn) {
                        if(!isset($M::$schema->properties[$fn])) continue;
                        if(is_int($label)) $label = $fn;
                        $fd = static::propToRel(null, $fn, $M::$schema->properties[$fn]);
                        foreach($fd as $rn=>$rv) break;
                        $rnc = S::compress64($rn.'.'.$rv[0]['name']);
                        if(!isset(static::$schema->relations[$rnc])) {
                            static::$schema->relations[$rnc] = ['local'=>$pk, 'foreign'=>$pk, 'type'=>'one', 'className'=>'Studio\\Model\\'.$rn, 'on'=>['`name`='.S::sql($rv[0]['name'])]];
                        }
                        $a['options']['scope']['review'][$label] = "$rnc.value _{$rv[0]['name']}";
                    }
                }
            }
            if(method_exists($M, 'prepareIndexApi')) {
                $a = $M::prepareIndexApi($a);
            }
        }
        return $a;
    }
}
