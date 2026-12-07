<?php
/**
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
use Studio\Collection;
use Studio\Model;
use Studio\Model\Contents;
use Studio\Model\Permissions;
use Studio\Model\Tags;
use Studio\Studio;
use Studio\Yaml;
use Studio\Exception\AppException;

class Entries extends Model
{
    public static 
        $schema,
        $schemaClass = 'Studio\\Schema\\Model',
        $layout='layout',                               // default layout
        $slots=array(                                   // default slots
            'header'=>null,
            'body'=>null,
            'footer'=>null,
        ),
        $slot='body',
        $slotElements = array('header', 'nav', 'footer'),
        $types = array(
            'page'=>'*Page',
            'feed'=>'*Newsfeed',
            'entry'=>'*Article',
            'file'=>'*Uploaded file',
        ),
        $api = [
            'page'=>'pages',
            'feed'=>'feeds',
            'entry'=>'entries',
            'file'=>'files',
        ],
        $pageDir='web',                                // where pages are stored (relative to S_VAR)
        $uploadDir,                                    // deprecated, use S::uploadDir
        $indexFile='index',                            // filename to use for directory reads
        $previewEntryType=array('feed','file','page'), // which entry types can be previewed
        $hostnames=[],                                 // list of hostnames that should be skipped in the link validation
        $rendered=[],
        $s = 1;

    protected $id, $title, $summary, $link, $source, $format, $published, $language, $type, $master, $version=false, $created, $updated=false, $expired, $Tag, $Contents, $Permission, $Child, $Parent, $Related, $Children, $ContentsDisplay;
    
    protected $dynamic=false, $wrapper, $modified, $credential;

    protected static $repoDir, $repos;

    public function __toString(): string
    {
        return $this->title
            . ' ('.(($this->type) ?$this->choicesTypes($this->type) :'').'#'.$this->id.')';
    }

    public function studioId($prefix=null)
    {
        if(!$prefix) {
            if(!$this->type) $this->refresh(['type']);

            if($this->type) {
                $prefix = ((isset(static::$api[$this->type])) ?static::$api[$this->type] :$this->type);
            } else {
                $prefix = 'site';
            }
        }

        return Studio::interfaceId($this, $prefix);
    }

    public function render(): void
    {
        if(Studio::$private) {
            $cch = 'private';
            if(!Studio::$staticCache) $cch .= ', no-cache';
            S::cacheControl($cch, Studio::$staticCache);
        } else if(Studio::$staticCache) {
            App::$afterRun['staticCache']=array('callback'=>array('Studio\\Studio','setStaticCache'));
            S::cacheControl('public', Studio::$cacheTimeout);
        }
        if($this->link!=S::scriptName()) S::scriptName($this->link);
        S::$variables['entry'] = $this;
        $m = 'render'.ucfirst(S::camelize($this->getType()));
        if(!method_exists($this, $m)) {
            Studio::error(404);
        }
        $r = $this->$m(null, ['renderPage'=>true]);
        S::$variables['template']=null;
        if(is_array($r)) {
            foreach($r as $k=>$v) {
                S::$variables[$k] = $v;
                unset($r[$k], $k, $v);
            }
        } else {
            S::$variables['layout'] = $r;
        }
        unset($r);
    }

    public function renderPage($body=null)
    {
        $master = $this->master;
        $c = $this->getCredentials('previewPublished');
        if(!$master || is_null($c)) {
            if(Studio::connected('content')) {
                $E = $this;
                $i = 5;
                while($E=$E->getParent()) {
                    $i--;
                    if(!$i) break;
                    if(!$master) {
                        $master=$E->master;
                    }
                    if(is_null($c)) {
                        $c = $E->getCredentials('previewPublished');
                    }
                    if($master && !is_null($c)) {
                        break;
                    }
                }
                unset($E);
            }
            if(is_null($c)) {
                $c = Studio::credential('previewPublished');
            }
        }
        if(is_null($c) && $this->credential) $c = $this->credential;
        else if($c==='*') $c = false;
        if($c && !(($U=S::getUser()) && $U->hasCredential($c, false))) {
            Studio::error($U->isAuthenticated() ?403 :401);
            return false;
        }

        if($c) {
            Studio::$private = (is_array($c))?($c):(array($c));
        }
        if(Studio::$private && is_array(Studio::$private) && !implode('', Studio::$private)) Studio::$private = [];
        if(Studio::$staticCache && !is_null($c)) {
            Studio::$staticCache=false;
        }
        $id = ($this->id)?($this->id):(S::hash($this->link, null, 'uuid'));
        unset($c);
        if(Studio::$staticCache && Studio::$cacheTimeout) {
            $ckey = 'studio/page/e'.$id.'-'.$this->version.'-'.S::$lang;
            if(($lmod=Cache::lastModified($ckey)) && (!Studio::$cacheTimeout || time()-$lmod < Studio::$cacheTimeout) && ($r=Cache::get($ckey))) {
                return $r;
            }
        }
        // layout file
        if(!isset(S::$variables['route'])) S::$variables = App::response();
        S::$variables['route']['layout'] = $master = Studio::templateFile($master, (!isset(S::$variables['route']['layout']))?null :S::$variables['route']['layout'], self::$layout, 'layout');

        // find out which slots are available. These should be configured either in
        // app.yml or as a routing parameter
        $slots = self::$slots;
        $add=array();
        $this->dynamic = false;
        if(!isset($slots['title']))$add['title']=$this->title;
        if(!isset($slots['meta'])) $add['meta']=array();
        else if(!is_array($slots['meta'])) $slots['meta']=array($slots['meta']);

        if(count($add)>0) {
            $slots = array_merge($add,$slots);
        }
        unset($add);
        foreach($slots as $slotname=>$slot) {
            if(is_null($slot)) {
                $slots[$slotname] = array();
            } else if(is_array($slot) && isset($slot[0])) {
                $slots[$slotname] = $slot;
            } else {
                $slots[$slotname] = array(array($slot));
            }
            unset($slotname, $slot);
        }
        $bodySlot = 'body';
        if($body) {
            if(isset($slots['body'])) {
                array_unshift($slots['body'], $body);
            } else {
                foreach($slots as $slotname=>$slot) {
                    $bodySlot = $slotname;
                    array_unshift($slots[$slotname], $body);
                    break;
                }
            }
        }

        self::$s=1;
        $dyn = false;
        if(($contents=$this->getRelatedContent()) && count($contents)>0) {
            foreach($contents as $i=>$C) {
                if($C->content_type=='php') {
                    $dyn = $this->dynamic = true;
                } else if($C->content_type=='widget') {
                    $d = $C->getContents();
                    if(isset($d['app']) && isset(Contents::$widgets[$d['app']]['cache']) && !Contents::$widgets[$d['app']]['cache'])
                        $dyn = $this->dynamic = true;
                    unset($d);
                }
                if(!($slot=$C->slot)) $slot = 'body';
                if(!isset($slots[$slot])) $slots[$slot]=array();
                if(!$C->entry) $C->entry=$this->id;
                $pos = (int)$C->position;
                if(!$dyn) {
                    if(!isset($slots[$slot][$pos])) $slots[$slot][$pos]='';
                    if(!is_array($slots[$slot][$pos])) {
                        $slots[$slot][$pos].= $C->render(true);
                    } else {
                        $slots[$slot][$pos][] = $C->render(true);
                    }
                } else {
                    if(!isset($slots[$slot][$pos])) {
                        $slots[$slot][$pos]=array();
                    } else if(!is_array($slots[$slot][$pos])) {
                        $slots[$slot][$pos]=array($slots[$slot][$pos]);
                    }
                    $slots[$slot][$pos][] = $C->render(false);
                }
                unset($contents[$i], $i, $C, $pos);
            }
        }

        if($this->id===Studio::$page && ($meta=Studio::config('render_meta'))) {
            $sm = $this->renderMeta($meta, $bodySlot);
            if(isset($slots[$bodySlot][0])) {
                if(is_array($slots[$bodySlot][0])) array_unshift($slots[$bodySlot][0], $sm);
                else $slots[$bodySlot][0] = $sm.$slots[$bodySlot][0];
            } else {
                $slots[$bodySlot][0] = $sm;
            }
            unset($sm);
        }

        if(!$dyn && $this->modified) {
            App::response(array('headers'=>array('Last-Modified'=>gmdate('D, d M Y H:i:s', $this->modified).' GMT')));
        } else {
            $this->modified = time();
        }

        $slots['meta'][] = '<meta http-equiv="last-modified" content="'. gmdate('D, d M Y H:i:s',$this->modified) . ' GMT" />';

        $sid = $this->studioId();
        $merge = array();
        $slotelements = array();
        foreach(static::$slotElements as $n) {
            if(is_string($n)) $slotelements[$n] = true;
        }

        $a = ['variables'=>[]];
        $parts = ['before', /*'export',*/ 'content', 'after'];
        if($dyn && Studio::$staticCache) Studio::$staticCache=false;
        foreach($slots as $slotname=>$slot) {
            ksort($slot);
            $a['variables'][$slotname] = '';

            foreach($slot as $slotfrag) {
                if(!is_array($slotfrag)) {
                    $a['variables'][$slotname] .= $slotfrag;
                } else {
                    foreach($slotfrag as $v) {
                        if(is_array($v)) {
                            foreach($parts as $part) {
                                if(isset($v[$part])) {
                                    $a['variables'][$slotname] .= $v[$part];
                                }
                            }
                        } else {
                            $a['variables'][$slotname] .= $v;
                        }
                    }
                }
                unset($slot, $slotfrag);
            }

            if($slotname!='meta' && $slotname!='title') {
                $merge[]=$slotname;
                $sa = '';
                if($slotname===$bodySlot && Studio::$schema) {
                    $sa = ' itemscope itemtype="'.S::xml(trim(Studio::$schema)).'"';
                }
                $a['variables'][$slotname] = "<div id=\"{$slotname}\" data-studio=\"{$sid}\"{$sa}>"
                  . S::get('before-'.$slotname)
                  . $a['variables'][$slotname]
                  . S::get($slotname)
                  . S::get('after-'.$slotname)
                  . '</div>';
                if(isset($slotelements[$slotname]) && $slotelements[$slotname]) {
                    $a['variables'][$slotname] = "<{$slotname}>{$a['variables'][$slotname]}</{$slotname}>";
                }
            }

            unset($slots[$slotname], $slotname, $slot);
        }
        if($merge && $this->wrapper && is_array($this->wrapper)) {
            foreach($this->wrapper as $n=>$s) {
                $mrg = array();
                $idx = null;
                foreach($merge as $i=>$slotname) {
                    if(in_array($slotname, $s)) {
                        if(is_null($idx)) {
                            $idx = $i;
                            $mrg[$idx] = "<div id=\"{$n}\">";
                        }
                        $mrg[$idx] .= (isset($a['variables'][$slotname])) ?$a['variables'][$slotname] :'';
                    } else {
                        $mrg[$i] = $slotname; 
                    }
                    unset($i, $slotname);
                }
                if(!is_null($idx)) {
                    $mrg[$idx] .= '</div>';
                    $merge = array_values($mrg);
                }
                unset($n, $s, $idx, $mrg);
            }
        }

        if($merge) {
            $a['variables']['content'] = '';
            foreach($merge as $slotname) {
                $a['variables']['content'] .= (substr($slotname, 0, 1)==='<') ?$slotname :$a['variables'][$slotname];
            }
        }
        if(!isset($a['variables']['meta'])) $a['variables']['meta'] = '';
        $a['variables']['meta'] .= S::meta();

        // in App::runTemplate
        if(App::$assets) {
            foreach(App::$assets as $i=>$n) {
                App::asset($n);
                unset(App::$assets[$i], $i, $n);
            }
        }
        if(Studio::$private) {
            Studio::$private = array_unique(Studio::$private);
            $cch = 'private';
            if(!Studio::$staticCache) $cch .= ', no-cache';
            S::cacheControl($cch, Studio::$staticCache);
            unset($cch);
        }
        $a['script'] = $master;
        $a['variables'] += App::response();
        $r = S::exec($a);
        unset($a);
        if(Studio::$staticCache && Studio::$cacheTimeout && isset($ckey)) {
            Cache::set($ckey, $r, Studio::$cacheTimeout);
        }

        return $r;
    }

    public function getFile()
    {
        $file = null;
        if($this->source) {
            $f = $this->source;
            if(strpos($f,'|')) {
                $fpart = explode('|', $f);
                $f = array_shift($fpart);
                if($fpart && !$this->format) $this->format = array_shift($fpart);
            } else if(!(($file=static::file($f)) && file_exists($file))
                && !file_exists($file=S_VAR.'/'.$f)
                && !file_exists($file=S_DOCUMENT_ROOT.'/'.$f)
                && !file_exists($file=App::config('app', 'document-root').'/'.$f)
            ) {
                $file = null;
            }
            if(file_exists($ufile=S::uploadDir().'/'.$f)) {
                if(!$file || filemtime($ufile)>filemtime($file)) {
                    $file = $ufile;
                }
            }
        }

        return $file;
    }

    public function filePreview($optimize=false)
    {
        if($this->type!='file') return false;

        if(!isset(S::$variables['cache-control'])) {
            if(Studio::$private) {
                $cch = 'private';
                if(!Studio::$staticCache) $cch .= ', no-cache';
                S::set('cache-control', $cch);
            } else {
                S::set('cache-control', 'public');
            }
        }

        $file = $this->getFile();
        if(!$file) {
            Studio::error(404);
            return false;
        }
    
        $link = $this->link;
        if(!$link) $link = S::scriptName();
        $fname = basename($link);
        if($optimize) {
            $ext = strtolower(preg_replace('/.*\.([a-z0-9]{1,5})$/i','$1',basename($file)));
            $actions=App::config('studio', 'assets_optimize_actions');
            $cache=S_VAR.'/optimize/'.md5_file($file);
            if(isset($actions[$optimize]) && in_array(strtolower($ext),$actions[$optimize]['extensions'])) {
                $options=$actions[$optimize];
                if(isset($options['params'])) $params=$options['params'];
                $method=$options['method'];
                $ext = strtolower(preg_replace('/.*\.([a-z0-9]{1,5})$/i','$1',$fname));
                $extl = ($ext)?('.'.$ext):(0);
                $cachefile = $cache.'.'.$optimize.$extl;
                if(file_exists($cachefile) && filemtime($cachefile)>filemtime($file))
                    $file = $cachefile;
                else {
                    $data='';
                    if(method_exists('Studio', $method))
                        $data=S::$method($file,$params);
                    else if(function_exists($method))
                        $data=$method($file,$params);
                    if($data!='') {
                        if(!is_dir(dirname($cachefile))) mkdir(dirname($cachefile),0777,true);
                        file_put_contents($cachefile, $data);
                        @chmod($cachefile,0666);
                        $file = $cachefile;
                    }
                }
            }
        }
        $format = ($this->format) ?(string)$this->format :S::fileFormat($file);
        if(!$format) {
            S::download($file);
        } else if(substr($format, -4)!='html') {
            S::download($file, $format);
        }

        return $file;
    }
    public function renderFile()
    {
        $c = $this->getCredentials('previewPublished');
        $U=S::getUser();
        if(is_null($c)) {
            $c = Studio::credential('previewPublished');
        }

        if($c && !(($U=S::getUser()) && $U->hasCredential($c, false))) {
            Studio::error($U->isAuthenticated() ?403 :401);
            return false;
        }
        $file = $this->filePreview();
        S::download($file, (string) $this->format);
    }

    public function renderEntry($template=false, $args=array())
    {
        if(is_array($template)) {
            if(!$args) $args = $template;
            $template = false;
        }
        if($this->type==='entry' && isset($args['renderPage']) && $args['renderPage'] && Studio::$page==$this->id) {
            return $this->renderPage();
        }
        $a = array('script'=>Studio::templateFile($template, 'studio_entry'),
            'variables'=>$this->asArray()
        );
        if(is_array($args) && count($args)>0)
            $a['variables'] +=$args;
        $a['variables']['entry']=$this;
        $r = S::exec($a);

        if(isset($args['renderPage']) && $args['renderPage'] && Studio::$page==$this->id) {
            return $this->renderPage($r);
        } else {
            return $r;
        }
    }

    public function renderFeed($template=false, $args=array())
    {
        static $atomExtensions = ['.xml', '.rss', '.feed'];
        $ext = (Studio::$extension) ?Studio::$extension :preg_replace('#.*(\.[a-z]+)?$#', '$1', S::scriptName());
        $tpl=($ext && in_array($ext, $atomExtensions)) ?'studio_atom' :'studio_feed';
        $template = Studio::templateFile($template, $tpl);

        return $this->renderEntry(basename($template, '.php'), $args);
    }
    

    public static function feedPreview(array $o)
    {
        $entry=false;
        if(isset($o['entry'])) {
            $entry = (is_object($o['entry']))?($o['entry']):(static::latest($o['entry']));
        }
        if($entry && !Studio::getPermission('previewEntry', $entry)) {
            $entry=false;
        }
        if(!$entry) return '';
        $o['entry']=$entry;
        if(isset($o['master'])) {
            return S::exec(array('script'=>$o['master'], 'variables'=>$o));
        }
        return '';
    }

    public function getType()
    {
        if(!$this->type && !$this->isNew()) {
            $this->refresh(['type']);
        }
        return $this->type;
    }

    public function getParent($scope=null, $filter=[])
    {
        if(!$this->id) return null;
        return static::find(array('Children.entry'=>$this->id),1,$scope,false);
    }

    public function getCredentials($role='previewPublished')
    {
        if(!is_null($this->credential)) {
            if(!is_array($this->credential)) return $this->credential;
            else if(isset($this->credential[$role])) return $this->credential[$role];
            else if(isset($this->credential['default'])) return $this->credential['default']; 
            else if(isset($this->credential['auth'])) return $this->credential['auth']; 
        }
        if($this->id && Studio::connected('content')) {
            $P = Permissions::find(array('entry'=>$this->id,'role'=>'previewPublished'),1,array('credentials'));
            if($P) {
                if($P->credentials) return explode(',', $P->credentials);
                else return false;
            }
        }
        return null;
    }

    public function previewPermission()
    {
        if($P = $this->getRelation('Permission', null, null, false)) {
            $html = (Api::format()=='html');
            $r = $g = $all = $none = null;
            $s = ($html) ?'' :[];
            foreach($P as $o) {
                if(!$r) $r = $o->choicesRole();
                if(!$g) $g = $o->choicescredentials();
                if(!$all) $all = S::t('Everyone', 'model-studio_permissions');
                if(!$none) $none = S::t('No one', 'model-studio_permissions');

                if($co=$o->credentials) {
                    if(!is_array($co)) {
                        if(substr($co, 0, 1)=='{') $co = S::unserialize($co, 'json');
                        else $co = preg_split('/\s*\,\s*/', $co, -1, PREG_SPLIT_NO_EMPTY);
                    }
                }

                if($co) {
                    $c = null;
                    foreach($co as $cid) {
                        $c .= (($c) ?', ' :'')
                            . ((isset($g[$cid])) ?$g[$cid] :$cid)
                            ;
                    }
                } else {
                    $c = $all;
                }

                if($html) {
                    if(isset($r[$o->role])) {
                        $c = $r[$o->role].': '.$c;
                    } else {
                        $c = $o->role.': '.$c;
                    }
                    $s .= '<li>'.S::xml($c).'</li>';
                } else {
                    $r[$o->role] = $c;
                }
            }
            if($html && $s) $s = '<ul>'.$s.'</ul>';

            return $s;
        }
    }

    /**
     * @return mixed[]
     */
    public function getAncestors($stopId=false, $scope='string'): array
    {
        $as = array();
        $a=$this;
        $found = false;
        if($a->id!=$stopId) {
            while($a=$a->getParent($scope)) {
                if($a->id==$stopId) {
                    $found=true;
                    break;
                }
                if($scope==='position' && $a->_position) array_unshift($as, $a->title.'<'.substr('000000'.$a->_position, -6).'>');
                else array_unshift($as, $a);
            }
        }
        if($stopId && !$found) $as=array();
        return $as;
    }

    public function getContent($type, $scope='content', $asCollection=false, $orderBy=null, $groupBy=null)
    {
        return $this->getContents(['content_type'=>$type]);

    }

    public function getContents($search=array(), $scope='content', bool $asCollection=false, $orderBy=null, $groupBy=null, ?int $limit=null)
    {
        if(!$this->id) return null;
        if(!is_array($search)) $search = array();
        $search['entry'] = $this->id;
        return Contents::find($search,$limit,$scope,$asCollection,$orderBy,$groupBy);
    }

    public function getEntries($search=array(), $scope='link', $asCollection=false, $orderBy=null, $groupBy=null, $limit=null)
    {
        if(!$this->id) return null;
        if(!is_array($search)) $search = [];
        $search['published<']=S_TIMESTAMP;
        $search['type'] = 'entry';
        if(!$orderBy) $orderBy = ['published'=>'desc', 'Related.updated'=>'desc'];
        return $this->getChildren($search, $scope, $asCollection, $orderBy, $groupBy, $limit);
    }

    public function getChildren($search=array(), $scope='link', bool $asCollection=false, $orderBy=null, $groupBy=null, $limit=null)
    {
        if(!$this->id) return null;
        if(!is_array($search)) $search = [];
        $search = ['|Related.parent' => $this->id ] + $search;
        $search['published<']=S_TIMESTAMP;
        if(!isset($search['type'])) {
            $search['type'] = ['page','feed'];
        }
        if(!$orderBy) {
            if($this->type=='feed') {
                $orderBy = ['published'=>'desc', 'title'=>'asc'];
            } else {
                $orderBy = ['Related.position'=>'asc', 'title'=>'asc'];
            }
        }
        if($limit==1) {
            $r = static::find($search,$limit,$scope,$asCollection,$orderBy,$groupBy);
            if($r) $r=[$r];
            return $r;
        }
        return static::find($search,$limit,$scope,$asCollection,$orderBy,$groupBy);
    }

    public function getTags($search=array(), $scope='link', $asCollection=false, $orderBy=null, $groupBy=null)
    {
        if(!$this->id) return null;
        if(!is_array($search)) $search = array();
        $search['entry'] = $this->id;
        $L = Tags::find($search,null,$scope,true,$orderBy,$groupBy);
        if($L) $L->setQueryKey('slug');
        else if($asCollection) $L = new Collection(null, 'Studio\\Model\\Tags', null, 'slug');
        else $L = [];

        return ($asCollection || !$L) ?$L :$L->getItems();
    }

    public function validateTags($v)
    {
        $rel = [];
        if($v) {
            if(!is_array($v)) $v = preg_split('/\s*\,\s*/', $v, -1, PREG_SPLIT_NO_EMPTY);
            $tags = $this->getTags();
            if(!$tags) $tags = [];
            foreach($v as $o) {
                $o = trim($o);
                if(!$o) continue;
                $k = S::slug($o);
                if(isset($tags[$k])) {
                    if($tags[$k]->tag!=$o) $tags[$k]->tag = $o;
                    $rel[] = $tags[$k];
                    unset($tags[$k]);
                } else {
                    $rel[] = ['entry'=>$this->id, 'tag'=>$o, 'slug'=>S::slug($o)];
                }
            }

            foreach($tags as $o) {
                $o->delete(false);
                $rel[] = $o;
            }
        }
        $this->setRelation('Tag', $rel);

        return $v;
    }

    public function validateTemplate($v)
    {
        return $v;
    }

    public static function repoData($url=null, $id=null, $prop='dir')
    {
        if(is_null(static::$repos)) {
            $repos = [];
            $repod = [];
            if(S_REPO_ROOT && ($rs = Studio::config('web-repos'))) {
                foreach($rs as $i=>$repo) {
                    if(isset($repo['enabled']) && !$repo['enabled']) continue;
                    $rn = (isset($repo['id']) && $repo['id']) ?$repo['id'] :$i;
                    if(is_dir($d=S_REPO_ROOT.'/'.$rn)) {
                        if(isset($repo['mount-src']) && ($msrc=preg_replace('#^([^\:]+\:|/+)#', '', $repo['mount-src'])) && !preg_match('#/\.\./#', $msrc) && !in_array($msrc, ['.', '/'])) $d .= '/'.$msrc;
                        $repo['id'] = $rn;
                        $repo['dir'] = $d;
                        $repos[$rn]=$repo;
                        $mu = (isset($repo['mount'])) ?$repo['mount'] :'';
                        if($mu==='/') $mu='';
                        if(is_array($mu)) {
                            foreach($mu as $local=>$mud) {
                                if(substr($mud, 0, 1)!=='/') $mud = '/'.$mud;
                                if(!isset($repod[$mud])) {
                                    if(is_int($local)) {
                                        $repod[$mud] = $d;
                                    } else {
                                        if($local && substr($local, 0, 1)!=='/') $local='/'.$local;
                                        if(is_dir($d.$local)) $repod[$mud] = $d.$local;
                                    }
                                }
                                unset($mu[$local], $local, $mud);
                            }
                        } else if(!isset($repod[$mu])) {
                            $repod[$mu] = $d;
                        }
                        unset($mu);
                    }
                    unset($rs[$i], $repo, $i, $d);
                }
                unset($rs);
            }
            if(!isset($repod[''])) {
                $repod[''] = S_DOCUMENT_ROOT;
            }
            static::$repoDir = $repod;
            static::$repos = $repos;
            unset($repod, $repos);
        }

        if(!is_null($url)) {
            return (isset(static::$repoDir[$url])) ?static::$repoDir[$url] :null;
        } else if(!is_null($id)) {
            return (isset(static::$repos[$id][$prop])) ?static::$repos[$id][$prop] :null;
        }
    }

    public static function repoLink($source)
    {
        if(!isset(static::$repos)) static::repoData();
        $d = '';
        if(strpos($source, ':')) {
            list($repo, $source) = explode(':', $source, 2);
            if(isset(static::$repos[$repo]['mount'])) {
                if(is_array(static::$repos[$repo]['mount'])) {
                    foreach(static::$repos[$repo]['mount'] as $rd=>$rurl) {
                        if(substr($source, 0, strlen($rd)+1)===$rd.'/') {
                            $d = $rurl;
                            $source = substr($source, strlen($rd));
                            unset($rd, $rurl);
                            break;
                        }
                        unset($rd, $rurl);
                    }
                } else {
                    $d = static::$repos[$repo]['mount'];
                    if(isset(static::$repos[$repo]['mount-src']) && static::$repos[$repo]['mount-src'] && substr($source, 0, strlen(static::$repos[$repo]['mount-src'])+1)===static::$repos[$repo]['mount-src'].'/') {
                        $source = substr($source, strlen(static::$repos[$repo]['mount-src']));
                    }
                }
            }
            unset($repo);
        }

        $lang = (Studio::$languages) ?implode('|', Studio::$languages) :S::$lang;
        if($lang) $lang = "(\.($lang))?";
        if(preg_match('/('.self::$indexFile.')?'.$lang.'\.(md|php|feed|media|html)$/', basename($source), $m)) {
            $source = substr($source, 0, strlen($source) - strlen($m[0]));
        }

        return $d ? (preg_replace('@/+$@', '', $d).$source) :$source;
    }

    // use $pat===true to return the probable file location  (doesn't need to exist)
    public static function file($url, $check=true, $pat=null)
    {
        static $pat0;
        if(!$check && !$pat && is_null($pat0)) {
            $pat0 = '{,.'.S::$lang.'}{,.'.implode(',.',array_keys(Contents::$contentType)).'}';
        }
        if(!$check && !$pat) $pat = $pat0;

        $urlp = ($url && $url!=='/') ?preg_replace('#/+$#', '', $url) :'';
        $d = null;
        static::repoData();
        if(static::$repos && $urlp) {
            if(($sp=strpos($urlp, ':')) && ($urld=substr($urlp, 0, $sp))) {
                if($urld=static::repoData(null, $urld)) {
                    $d = $urld;
                    $urlp = substr($urlp, $sp+1);
                }
            } else {
                $urld = $urlp;
                while($urld) {
                    if($urld==='/') $urld='';
                    if(isset(static::$repoDir[$urld])) {
                        $d = static::$repoDir[$urld];
                        $urlp = substr($urlp, strlen($urld));
                        break;
                    }
                    $urld = (strpos($urld, '/')!==false) ?preg_replace('#/[^/]*$#', '', $urld) :'';
                }
            }
            unset($urld);
        }
        if(is_null($d)) {
            $d = static::$repoDir[''];
        }

        $r = [];
        $f   = $d.$urlp;
        $g = (strpos($urlp, '{')===false);
        if(!preg_match('/\.[a-z0-9]+$/', $urlp) && ($fs = self::indexFile($f, $pat))) {
            $r = $fs;
            unset($fs);
        } else if($g) {
            if($pat===true || file_exists($f)) $r[] = $f;
            else if(!$check) $r = S::glob($f.$pat);
        } else if($pat===true) {
            $r = S::glob(($check) ?$f :$f.$pat0, true);
        } else {
            $r = S::glob(($check) ?$f :$f.$pat);
        }
        if($check || $pat===true) {
            return ($r) ?$r[0] :null;
        }

        return $r;
    }

    public static function meta(&$p): ?string
    {
        $m = null;
        if(preg_match('/^\<\!\-\-[\s\n]*\-\-\-/', $p, $x) && ($n = strpos($p, '-->'))) {
            $m = substr($p, strlen($x[0]) -3, $n - strlen($x[0]) + 3);
            $p = substr($p, strlen($m)+strlen($x[0]));
            unset($x, $n);
        } else if(substr($p, 0, 2)=='/*') {
            $m = substr($p,3,strpos($p,'*/')-3);
            $p = substr($p, strlen($m)+5);
        }
        return $m;
    }

    public static function findPage(&$url, $multiview=false, $redirect=false)
    {
        // get file-based page definitions
        $P=null;
        $sn = $url;
        if(!$multiview) {
            if($pages = static::file(str_replace('.', '{-,.}', $url), false)) {
                foreach($pages as $page) {
                    if($P=self::_checkPage($page, $url, $multiview)) {
                        break;
                    }
                }
            }
            // redirect rules: if it's a folder, S::scriptName() must end with / otherwise, can't end with /
            if($P && $redirect && $P->link!==$sn) {
                S::redirect($P->link);
            }
        } else if($url) {
            if(in_array('php', Contents::$multiviewContentType) && ($f=static::file($url.'.php')) && is_file($f))
                $P=self::_checkPage($f, $url, $multiview);
            if(in_array('md', Contents::$multiviewContentType) && ($f=static::file($url.'.md')) && is_file($f))
                $P=self::_checkPage($f, $url, $multiview);
        }

        return $P;
    }

    protected static function _checkPage($page, &$url, $multiview=false, $extAttr=null)
    {
        if(is_dir($page)) return;
        $base = preg_replace('/([^\.])\..*/', '$1', basename($page));
        if($base===static::$indexFile && substr($url, -1)!=='/' && basename($url)!==static::$indexFile) $url .= '/';
        $pn = basename($page);
        //if(substr($pn, 0, strlen($base)+1)==$base.'.') $pn = substr($pn, strlen($base)+1);
        $pp = explode('.', $pn);
        if(in_array('_tpl_', $pp)) return; // templates cannot be pages, neither .dotted files
        $ext = strtolower(array_pop($pp));
        //if(is_array(Contents::$disableExtensions) && in_array($ext, Contents::$disableExtensions)) return;

        if($ext=='html' && stripos(fgets(fopen($page, 'r')), 'doctype')) $isPage=false;
        else $isPage = isset(Contents::$contentType[$ext]);

        if($isPage) {
            if($pn==$base) return; // cannot access content directly
            else if($base.'.'.$ext!=$pn && $base.'.'.S::$lang.'.'.$ext!=$pn) return; // cannot have slots/position
            // last condition: cannot have any valid slotname within $pp > 0
            foreach(array_keys(static::$slots) as $slot) {
                if(in_array($slot, $pp)) return;
                unset($slot);
            }
            $format='text/html';
        } else {
            $format = (isset(S::$formats[$ext]))?(S::$formats[$ext]):(null);
        }
        $meta=[];

        if($isPage) {
            $p = file_get_contents($page);
            // look for metadata in comments
            $m = null;
            if(preg_match('/^\<\!\-\-[\s\n]*\-\-\-/', $p, $r) && ($n = strpos($p, '-->'))) {
                $m = substr($p, strlen($r[0]) -3, $n - strlen($r[0]) + 3);
                $p = substr($p, strlen($m)+strlen($r[0]));
                unset($r, $n);
            } else if(substr($p, 0, 2)=='/*') {
                $m = substr($p,3,strpos($p,'*/')-3);
                $p = substr($p, strlen($m)+5);
            } else if($multiview) return;

            if($m) {
                $meta = Yaml::load($m);
                if(!is_array($meta)) $meta = [];
                else if($multiview && (!isset($meta['multiview']) || !$meta['multiview'])) return;
            }
        } else if($multiview) return;

        $id = $source = null;
        if($extAttr) {
            $source = ((isset($extAttr['src'])) ?$extAttr['src'] :'').substr($page, strlen($extAttr['file']));
        } else if(S_REPO_ROOT && strpos($page, S_REPO_ROOT.'/')===0) {
            $source = preg_replace('#^/?([^/]+)/(.+)$#', '$1:/$2', substr($page, strlen(S_REPO_ROOT)+1));
        } else {
            $source = substr($page, strlen(S_DOCUMENT_ROOT));
        }
        if(Studio::connected('content') && ($E=self::find(['source'=>$source],1,['id']))) {
            $id = $E->id;
            unset($E);
        }
        if($url===true) {
            $urlb = '';
            $urlr = $source;
            if($extAttr) {
                if(isset($extAttr['url']) && $extAttr['url']) $urlb = $extAttr['url'];
                if(isset($extAttr['src']) && substr($urlr, 0, strlen($extAttr['src']))==$extAttr['src']) $urlr = substr($urlr, strlen($extAttr['src']));
            }
            if($p=strrpos($urlr, ':')) $urlr = substr($urlr, $p);
            $url = $urlb;
            if($url) {
                if(substr($url, 0, 1)!=='/') $url='/'.$url;
                if(substr($url, -1)==='/' && $url!=='/') $url = substr($url, 0, strlen($url)-1);
            }

            if($urlr) {
                $url .= (substr($urlr, 0, 1)==='/') ?$urlr :'/'.$urlr;
            }

            if($isPage) {
                $url = preg_replace('/\.[a-z]+$/', '', $url);
            }
        }

        $meta = static::loadMeta($url, $page, $meta);
        $burl = basename($url);
        if($isPage && $burl===static::$indexFile && basename($source)===$burl.'.'.$ext) {
            $url = substr($url, 0, strlen($url) - strlen(static::$indexFile));
        }
        $t = date('Y-m-d\TH:i:s', ($m=filemtime($page)) ?$m :(int)S_TIMESTAMP);
        $d = [
            'id'  => $id,
            //'id'=>S::hash($id, null, 'uuid'),
            'source' => $source,
            'link' => ($multiview) ?$url :self::repoLink($source),
            'published' => $t,
            'format' => $format,
            'type' => ($isPage)?('page'):('file'),
            'updated' => $t,
        ];
        if(!$multiview && $url!==$d['link'] && preg_match('@^'.preg_replace('/[\.\-]/', '[\\.\\-]', $url).'$@', $d['link'])) {
            $d['link'] = $url;
        }
        if($extAttr) {
            $d['title'] = str_replace(['_', '-'], ' ', basename($url));
            if($m=filectime($page)) $d['created'] = date('Y-m-d\TH:i:s', $m);
            $d['__skip_timestamp_created'] = true;
            $d['__skip_timestamp_updated'] = true;
        }

        if(S::isempty($d['id'])) unset($d['id']);

        $cn = get_called_class();
        $P = new $cn($d);

        // reindex?
        if($meta) {
            foreach($meta as $fn=>$v) {
                if(property_exists($P, $fn)) {
                    if($fn=='layout' || $fn=='slots') static::$$fn = $v;
                    else $P->$fn = $v;
                }
                unset($meta[$fn], $fn, $v);
            }
        }
        unset($meta, $t, $id, $format, $isPage);
        return $P;
    }

    public static function loadMeta($url, $page=null, array $meta=array()): array
    {
        if(is_null($page) && $url) {
            $page = static::file($url, false);
            if(!$page) $page = '';
            else if($page && is_array($page)) $page = array_shift($page);
        }

        // get metadata
        if(file_exists($mf=$page.'.'.S::$lang.'.meta') || file_exists($mf=$page.'.meta')) {
            $m = Yaml::load($mf);
            if(is_array($m)) {
                $meta += $m;
            }
            unset($m);
        }
        $d=$url;
        $p=preg_replace('#/'.static::$indexFile.'.[a-z]+$#', '', $page);
        while(strrpos($d, '/')!==false) {
            if(file_exists($mf=$p.'/.meta')) {
                $m = Yaml::load($mf);
                if(is_array($m)) {
                    foreach($meta as $mn=>$mv) if(!$mv) unset($meta[$mn]); // ignore blanks
                    $meta += $m;
                }
                unset($m);
            }
            if(file_exists($mf=$p.'.meta')) {
                $m = Yaml::load($mf);
                if(is_array($m)) {
                    foreach($meta as $mn=>$mv) if(!$mv) unset($meta[$mn]); // ignore blanks
                    $meta += $m;
                }
                unset($m);
            }
            unset($mf);
            $d = substr($d, 0, strrpos($d, '/'));
            $p = (strrpos($p, '/')!==false) ?substr($p, 0, strrpos($p, '/')) :'';
        }
        unset($d, $p);

        if($meta) {
            if(isset($meta['link']) && $meta['link']!=$url && $meta['link']!=S::requestUri()) {

                if(isset($meta['credential']) && $meta['credential'] && !(($U=S::getUser()) && $U->hasCredential($meta['credential'], false))) {
                    unset($meta['link']);
                } else {
                    S::redirect($meta['link']);
                }
            }
            if(isset($meta['languages'])) Studio::$languages = $meta['languages'];
            Studio::addResponse($meta);
        }
        return $meta;
    }


    /**
     * Content loader
     *
     * Load all contents, including template-based information
     * [__tpl__.]?[baseurl][.slot]?[.position]?[.lang]?.ext
     */
    public function getRelatedContent($where='', $wherep=array(), $checkLang=true, $checkTemplate=true)
    {
        $this->modified = strtotime($this->updated);
        if($this->id) {
            $published = !(Studio::$private);
            $f = array(
                '|entry'=>$this->id,
                '|ContentsDisplay.link'=>array('*', $this->link),
            );
            if(substr($this->link, -1)!=='/') $f['|ContentsDisplay.link'][] = $this->link.'/';
            if(strrpos($this->link, '/')>1) {
                $l = substr($this->link, 0, strrpos($this->link, '/'));
                while($l) {
                    $f['|ContentsDisplay.link'][] = $l.'/';
                    $l = substr($l, 0, strrpos($l, '/'));
                }
            }
            $r = Contents::find($f,null,null,false,['position'=>'asc']);
            if($r) {
                $updated = false;
                foreach($r as $i=>$o) {
                    if($o->entry!=$this->id) {
                        // confirm matching ContentsDisplay
                        if(!$o->showAt($this->link)) {
                            $updated = true;
                            unset($r[$i]);
                        }
                    }
                    unset($i, $o);
                }
                if($updated && $r) $r = array_values($r);

            }
            if(!$this->source) {
                return $r;
            }
        } else {
            $r = null;
        }

        // get file-based page definitions
        static $pat;
        if(is_null($pat)) {
            $pat = '{,.*}{,.'.S::$lang.'}{.'.implode(',.',array_keys(Contents::$contentType)).'}';
        }
        $u = $this->link;
        if(preg_match('/\.[a-z0-9]+$/i', $u, $m) && in_array($m[0], Studio::config('allowedExtensions'))) {
            $u = substr($u, 0, strlen($u) - strlen($m[0]));
        }
        if(strpos($u, '.')) $u = str_replace('.', '{-,.}', $u);
        if(!($pages = self::file($u, false, $pat))) {
            $pages = [];
        }
        if($checkTemplate) {
            $tu = [];
            $tpld=Studio::templateDir();
            $tpld = (count($tpld)===1) ?$tpld[0] :'{'.implode(',', $tpld).'}';
            while(strrpos($u, '/')!==false) {
                $u = substr($u, 0, strrpos($u, '/'));
                if($found = self::file($u.'/_tpl_.', false, '*')) {
                    foreach($found as $fp) {
                        $bfp = basename($fp);
                        if(!isset($tu[$bfp])) $tu[$bfp] = $fp;
                        unset($bfp, $fp);
                    }
                }
                $found=null;
                if($found = S::glob($tpld.$u.'/_tpl_.*')) {
                    foreach($found as $fp) {
                        $bfp = basename($fp);
                        if(!isset($tu[$bfp])) $tu[$bfp] = $fp;
                        unset($bfp, $fp);
                    }
                }
                $found=null;
            }

            if($tu) {
                $pages = array_merge($pages, array_values($tu));
            }
            unset($tu);
        }
        unset($f, $u);
        $sort = false;
        if($pages) {
            //$link = (substr($this->link, -1)=='/')?(self::$indexFile):(basename($this->link));
            if(!$r) $r=array();
            foreach($pages as $page) {
                if(is_dir($page)) continue;
                $C = Studio::content($page, $checkLang, $checkTemplate);
                $mod=null;
                if($C) {
                    $mod = ($C->updated) ?S::strtotime($C->updated) :null;
                    if($mod && $mod > $this->modified) $this->modified = $mod;
                    if($C->_position) {
                        if(!isset($r[$C->_position])) $r[$C->_position] = $C;
                        $sort = true;
                    } else {
                        $r[] = $C;
                    }
                }
                unset($C, $page, $mod);
            }
            unset($link);
            if($sort) {
                ksort($r);
                unset($sort);
            }
        }

        unset($pages);
        return $r;
    }


    public function validateLink($v): string
    {
        $v = trim($v);
        if(static::$hostnames && preg_match('#^(https?:)?//([^/]+)(/|$)#', $v, $m)) {
            if(in_array($m[2], static::$hostnames)) {
                $v = substr($v, strlen($m[0])-strlen($m[3]));
            }
        }

        if(App::request('post', 'link')) {
            if($this->id && !$this->type) $this->refresh(['type']);

            if($this->type=='page' || $this->type=='file') {
                // search for duplicates
                $q = ['type'=>['page', 'file'], 'link'=>$v];
                if($this->id) $q['id!=']=$this->id;
                if(self::find($q,1,['link'])) {
                    throw new AppException(S::t('There\'s already a page or file with this link.', 'exception'));
                }
            }
        }

        return $v;
    }

    public function previewRelated()
    {
        if($L=$this->getAncestors(null, 'string')) {
            $n = S::xml((string) array_pop($L));
            if($L) {
                $sep = Studio::config('breadcrumb_separator');
                $n = '<em>'.S::xml(implode($sep, $L).$sep).'</em>'.$n;
            }
            return $n;
        }
    }

    public function previewLink()
    {
        $v = null;
        if($this->link) {
            $v = $this->validateLink($this->link);
        }

        if(Api::format()=='html') {
            $v = '<a class="z-ellipsis" title="'.S::xml(S::buildUrl($v)).'" href="'.S::xml($v).'" target="_blank">'.S::xml($v).'</a>';
        }
        return $v;
    }

    public function previewTitleTags()
    {
        $t = (isset($this->_title_tags)) ?$this->_title_tags :$this->title;
        if(Api::format()=='html') {
            $t = S::xml($t);
            if($s=$this->previewTags(true)) {
                $t = '<span class="i-float-right">'.$s.'</span>'.$t;
            }
        }

        return $t;
    }

    public function previewTags($link=null)
    {
        static $url;
        if($T = $this->getRelation('Tag', null, 'link', false)) {
            $html = (Api::format()=='html');
            if(is_null($link)) $link = $html;
            $s = ($html) ?null :[];
            if($link && is_null($url)) {
                $url = Studio::$home.'/site';
                $tag = S::slug(S::t('Tag', 'model-studio_entries'));
                if(in_array(S::scriptName(true), [$url, $url.'/list'])) {
                    $qso = array_diff_key(App::request('get'), ['_uid'=>null, 'ajax'=>null, $tag=>null]);
                    $url .= (($qso) ?'?'.http_build_query($qso).'&' :'?').$tag.'=';
                } else {
                    $url .= '?'.$tag.'=';
                }
                unset($qso);
            }
            foreach($T as $i=>$o) {
                if($html) {
                    $s.= ($link) ?'<a class="s-i-a s-tag" href="'.S::xml($url.$o->slug).'">'.S::xml($o->tag).'</a>' :'<span class="s-tag">'.S::xml($o->tag).'</span>';
                } else {
                    $s[$o->slug] = $o->tag;
                }
                unset($T[$i], $i, $o);
            }
            unset($T);
            return $s;
        }
    }

    public function apiLink(): string
    {
        if(!$this->type) $this->refresh(['type']);

        return Studio::$home.'/'.((isset(static::$api[$this->type])) ?static::$api[$this->type] :$this->type).'/preview';
    }

    public static function executeNext($Api=null): void
    {
        if(App::request('headers', 'x-studio-action')==='api' && ($ref=App::request('headers', 'x-studio-api'))) {
                // /_studio/feeds/preview/31
            $url = $ref;
            if(substr($ref, 0, $p=strlen(Studio::$home)+1)==Studio::$home.'/') {
                $urlp = explode('/', substr($ref, $p));
                if(count($urlp)===3) {
                    if(in_array($urlp[0], static::$api) && $urlp[1]==='preview' && ($E=static::find(['id'=>$urlp[2],'type!='=>(array_search($urlp[0], static::$api))],1,['type']))) {
                        $url = Studio::$home.'/'.static::$api[$E->type].'/'.$urlp[1].'/'.$urlp[2];
                    }
                    unset($E);
                }
                unset($urlp);
            }
        } else {
            $url = Studio::$home.'/site';
        }

        if($Api) $Api->redirect($url);
        else S::redirect($url);
    }

    public function previewContents(): ?string
    {
        $slots = [];
        if($L=$this->getContents([], 'content', false, ['position'=>'asc', 'id'=>'desc'])) {
            foreach($L as $o) {
                $ct = ($o->content_type) ?$o->content_type :'text';
                $slot = ($o->slot) ?$o->slot :static::$slot;
                if(!isset($slots[$slot])) $slots[$slot] = '';
                else $slots[$slot] .= '<hr />';
                $slots[$slot] .= $o->previewContent()
                    . '<dl class="s-api-field i1s2"><dt>'.S::t('Content Type', 'model-studio_contents').'</dt><dd>'.$o->previewContentType().'</dd></dl>'
                    . '<dl class="s-api-field i1s2"><dt>'.S::t('Position', 'model-studio_contents').'</dt><dd>'.S::xml($o->position).'</dd></dl>'
                    ;
            }
            unset($E);
        }
        $r = null;
        foreach(static::$slots as $slot=>$c) {
            if(isset($slots[$slot])) {
                $r .= '<strong>'.S::t(ucfirst(str_replace(['-', '_'], ' ', trim($slot, '-_'))), 'model-studio_contents').'</strong>';
                $r .= '<div class="s-items">'.$slots[$slot].'</div>';
                unset($slots[$slot]);
            }
        }

        return $r;
    }

    public function previewContentsInline()
    {
        if($L=$this->getContents(null, ['content'])) {
            $r = null;
            foreach($L as $o) {
                $r .= $o->renderSource();
                if(strlen($r)>750) break;
            }

            $c = (strpos($r, '<img')!==false) ?'z-ellipsis z-clip' :'z-ellipsis';
            return '<span class="'.$c.'" title="'.S::xml(substr(strip_tags($r), 0, 500)).'">'
                . $r
                . '</div>';
        }
    }

    public function getStudioLink()
    {
        if($this->id && strpos($this->id, '-')!==false) {
            // grouped folder
            $url = (isset($this->_studio_link)) ?$this->_studio_link :$this->link;
            return ['_studio_link' => Studio::$home.'/i/q?url='.urlencode($url)];
        }


        if(!isset($this->type)) {
            $this->refresh(['type']);
        }

        if($this->type) {
            return Studio::$home.'/'.$this->type.'/q';
        }
    }

    public function previewSource()
    {
        $this->refresh(['source', 'format']);
        if(!$this->source) return;

        if(Api::format()=='html' && ($f=$this->getFile())) {
            if(substr($this->format, 0, 6)=='image/') {
                return '<img class="z-app-image" src="data:'.S::xml($this->format).';base64,'.base64_encode(file_get_contents($f)).'" alt="'.S::xml($this->title).'" />';
            }
            return basename($f);
        }

        return $this->source;
    }

    public function previewStudioLink()
    {
        $url = (isset($this->_studio_link)) ?$this->_studio_link :$this->link;
        $html = (Api::format()=='html');

        $url = '/'.basename($url);

        if($this->id && strpos($this->id, '-')!==false) {
            // grouped folder
        }


        return ($html) ?\S::xml($url) :$url;

    }

    public function previewType()
    {
        if($this->type) {
            return S::xml($this->choicesTypes($this->type));
        }
    }

    public function choicesTypes($type=null)
    {
        static $r;

        if(is_null($r)) {
            $r = [];
            foreach(static::$types as $k=>$v) {
                if(substr($v, 0, 1)==='*') {
                    $v = S::t(substr($v, 1), 'model-'.static::$schema->tableName);
                }
                $r[$k] = $v;
            }

        }

        if($type) {
            if(isset($r[$type])) {
                return $r[$type];
            }
            return;
        }

        return $r;
    }

    public function choicesMaster()
    {
        static $master;

        if(!$master && Studio::$indexTimeout) {
            $master = Cache::get('studio/entry/master', Studio::$indexTimeout);
        }

        if(!$master) {
            $master = [];
            $g = Studio::templateDir();
            while($g) {
                $d = array_shift($g);
                if(is_dir($d) && ($nd=glob($d.'/*'))) {
                    $g = array_merge($g, $nd);
                } else if(is_file($d) && substr($d, -4)=='.php') {
                    $n = $l = basename($d, '.php');
                    if(!isset($master[$n])) {
                        $c = file_get_contents($d);
                        if(strpos($c, '<html')!==false) {
                            if(preg_match('#^\<\?php\s*\n/\*\*?\s*\n\s*\*?([^\n]+)#s', $c, $m)) {
                                $l = trim($m[1]).' ('.$n.')';
                            }
                            $master[$n] = $l;
                        }
                        unset($c);
                    }
                    unset($n, $l);
                }
                unset($d, $nd);
            }
            if($master && Studio::$indexTimeout) {
                Cache::set('studio/entry/master', $master, Studio::$indexTimeout);
            }
        }

        return $master;
    }

    public function previewSummary(): string
    {
        return S::markdown($this->summary);
    }

    public static function executeList(array $Interface, $req=[]): void
    {
        $A = $Interface['text'];

        $A['listLimit'] = 100;
        $A['listOffset'] = 0;
        $p=App::request('get', $Interface::REQ_OFFSET);
        if($p!==null && is_numeric($p)) {
            $p = (int) $p;
            if($p < 0) {
                $p = $p*-1;
                if($p > $count) $p = $p % $count;
                if($p) $p = $count - $p;
            }
            $A['listOffset'] = $p;
        } else if(($pag=App::request('get', $Interface::REQ_PAGE)) && is_numeric($pag)) {
            if(!$pag) $pag=1;
            $A['listOffset'] = (($pag -1)*$A['listLimit']);
            if($A['listOffset']>$count) $A['listOffset'] = $count;
            $Interface::$headers['offset'] = $A['listOffset'];
        } else if(isset($Interface::$headers['limit'])) {
            $Interface::$headers['offset'] = $A['listOffset'];
        }

        $q = $Interface['search'];

        if(!is_array($q)) $q = [];

        $url = null;
        if(isset($q[0])) {
            $q += $q[0];
            unset($q[0]);
        }

        $url0 = null;
        if(isset($q['link'])) {
            $url = $q['link'];
            unset($q['link']);
            $Interface['search'] = $q;
            if($url) {
                if(substr($url, 0, 1)!='/') $url = '/'.$url;
                if(strlen($url)>1 && substr($url, -1)!=='/') {
                    $url0 = $url;
                    $url .= '/';
                }
            }
        } else {
            $url = '/';
        }
        $q['type'] = static::$previewEntryType;
        if($url0) {
            $q[] = [
              '|left(`link`,'.(strlen($url)).')'=>$url,
              '|link'=>$url0,
            ];
        } else {
            $q['left(`link`,'.(strlen($url)).')']=$url;
        }

        // $q['published<']=S_TIMESTAMP;
        $link = 'substring_index(`link`, \'/\', '.(substr_count($url, '/')+1).')';

        $scope = static::$schema->scope['list'];
        $scope['*Link'] = $link.' _studio_link';
        $A['list'] = static::find($q,null,$scope, true, [$link=>'asc'], [$link]);
        $A['count'] = ($A['list']) ?$A['list']->count() :0;
        $Interface['text'] = $A;
    }

    public static function executeSitemap($Api=null): void
    {
        $params = App::request('get', 'q');

        $q = [];
        if($params) {
            $q = [
                '|id'=>$params,
                '|title%='=>$params,
                '|summary%='=>$params,
                '|link%='=>$params,
            ];
        }
        $q['type'] = ['page', 'feed'];//static::$previewEntryType;
        //$q['Relation.parent'] = null;

        $r = [];
        $s = [];
        $p = [];
        $sep = Studio::config('breadcrumb_separator');
        $L = static::find($q, null, ['id', 'title', 'Relation.Parent.title _parent_title', 'Relation.parent _parent', 'Relation.position _parent_position'], false, ['title'=>'asc'],['id']);
        if($L) {
            foreach($L as $o) {
                $g = $o->_parent_title;
                $p[$o->id] = $o->_parent;

                if($g) {
                    //if(isset($p[$o->_parent])) {}
                    $t = implode($sep, $o->getAncestors(null, 'position')).$sep;
                    $g = preg_replace('#<[0-9]+>#', '', $t);
                } else {
                    $t = $o->title;
                }
                $r[] = ['value'=>$o->id, 'label'=>$o->title, 'group'=>$g];
                $s[] = $t;
            }
        }
        if($r) {
            @array_multisort($r, SORT_ASC, SORT_STRING, $s);
        }
        $flags = JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES;
        if($Api && $Api::$pretty) $flags = $flags|JSON_PRETTY_PRINT;
        S::output(json_encode(array_values($r), $flags), 'json');
    }

    public static function executePages($Api=null): void
    {
        $params = App::request('get', 'q');

        $q = [];
        if($params) {
            $q = [
                '|id'=>$params,
                '|title%='=>$params,
                '|summary%='=>$params,
                '|link%='=>$params,
            ];
        }
        $q['type'] = App::request('get', 'type');
        if(!$q['type']) $q['type'] = ['page', 'feed'];//static::$previewEntryType;
        //$q['Relation.parent'] = null;

        $r = [];
        $s = [];
        $p = [];
        $sep = Studio::config('breadcrumb_separator');
        $L = static::find($q, null, ['id', 'title', 'Relation.Parent.title _parent_title', 'Relation.parent _parent', 'Relation.position _parent_position'], false, ['title'=>'asc'],['id']);
        if($L) {
            foreach($L as $o) {
                $g = $o->_parent_title;
                $p[$o->id] = $o->_parent;

                if($g) {
                    //if(isset($p[$o->_parent])) {}
                    $t = implode($sep, $o->getAncestors(null, 'position')).$sep;
                    $g = preg_replace('#<[0-9]+>#', '', $t);
                } else {
                    $t = $o->title;
                }
                $r[] = ['value'=>$o->id, 'label'=>$o->title, 'group'=>$g];
                $s[] = $t;
            }
        }
        if($r) {
            @array_multisort($r, SORT_ASC, SORT_STRING, $s);
        }
        $flags = JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES;
        if($Api && $Api::$pretty) $flags = $flags|JSON_PRETTY_PRINT;
        S::output(json_encode(array_values($r), $flags), 'json');
    }

    public function childrenOptions(array &$r): void
    {
        if($L = $this->getChildren(null, 'string')) {
            foreach($L as $i=>$o) {
                $r[$o->id] += ['value'=>$o->id, 'label'=>$o->title, 'position'=>1, 'className'=>'z-indent'];
                $r[$this->id] += ['value'=>$this->id, 'label'=>$this->title, 'position'=>$i+2, 'className'=>'z-nolabel'];
                //$o->childrenOptions($r);
            }
        }
    }

    public static function fromFile($file, $attr=[])
    {
        return self::_checkPage($file, true, false, $attr);
    }

    // use $pat===true to return the probable file location  (doesn't need to exist)
    public static function indexFile($file, $pat=null): array
    {
        static $pat0;

        $f = preg_replace('#/+$#', '', $file) . '/' . static::$indexFile;
        if((!$pat || $pat===true) && is_null($pat0)) {
            $pat0 = '{,.'.S::$lang.'}{,.'.implode(',.',array_keys(Contents::$contentType)).'}';
        }
        if(is_null($pat)) $pat = $pat0;

        if($pat===true) {
            return S::glob($f.$pat0, true);
        } else {
            return S::glob($f.$pat);
        }
    }

    public function renderMeta($meta=null, $bodySlot='body'): ?string
    {
        if(isset(self::$rendered[$this->id])) return null;
        self::$rendered[$this->id] = true;
        if(!is_array($meta)) $meta = ['title', 'summary', 'tags', 'published'];
        $s = null;
        $after = null;
        if($this->id==Studio::$page) {
            $this->refresh(['title', 'summary', 'link']);
            if(in_array('title', $meta) && ($m=$this->title)) $s .= '<h1'.((Studio::$schema) ?' itemprop="name"' :'').'>'.S::xml($m).'</h1>';
            if(in_array('summary', $meta) && ($m=$this->summary)) {
                $m = trim(S::safeHtml($m));
                if($m) {
                    if(!preg_match('#<(p|div|h[1-9])[ >]#i', $m)) $m = '<p>'.trim($m).'</p>';
                    $s .= '<div class="p-about"'.((Studio::$schema) ?' itemprop="about"' :'').'>'.$m.'</div>';
                }
            }
            if(in_array('tags', $meta) && ($m=$this->getTags())) {
                $after .= '<p class="p-keywords"'.((Studio::$schema) ?' itemprop="keywords"' :'').'>'.S::xml(implode(', ', $m)).'</p>';
            }
            if(in_array('published', $meta) && ($m=$this->published)) {
                $after .= '<p class="p-published"'.((Studio::$schema) ?' itemprop="datePublished" content="'.S::xml($m).'"' :'').'>'.S::date($m).'</p>';
            }
            if($after) S::set('after-'.$bodySlot, S::get('after-'.$bodySlot).$after);
        } else {
            if(in_array('title', $meta) && ($m=$this->title)) $s .= '<h3>'.(($this->link) ?'<a href="'.S::xml($this->link).'">'.S::xml($m).'</a>' :S::xml($m)).'</h3>';
            if(in_array('summary', $meta) && ($m=$this->summary)) $s .= '<div class="p-summary">'.$m.'</div>';
        }

        return $s;
    }
}