#!/usr/bin/env php
<?php

/**
 * @file
 * Install the template as a new Drupal extension, based on user input.
 *
 * It runs once per fresh copy of the template and deletes itself unless the
 * 'Remove this script' prompt is answered 'no'. In an empty directory, it
 * downloads the template of its own version first and runs the installer of
 * that template.
 *
 * Environment variables:
 * - SCRIPT_RUN_SKIP: Set to '1' to skip running of the script. Useful when
 *   unit-testing or requiring this file from other files.
 * - INSTALL_*: Set environment variables to pre-fill prompts
 *   (e.g. INSTALL_NAME, INSTALL_TYPE, INSTALL_DRUPAL_VERSION).
 * - INSTALL_BRANCHES: The branches the shipped workflows run on,
 *   comma-separated, as names or patterns. Defaults to the 'push' branches of
 *   the committed '.github/workflows/test.yml', or to '[0-9]+.x' after the
 *   default branch of 'origin' and the current branch that '[0-9]+.x' doesn't
 *   match.
 * - INSTALL_GITHUB_REPOSITORY: The GitHub repository the README badges name,
 *   as 'owner/name'. Defaults to the GitHub 'origin' remote of the git
 *   repository that the current directory is the root of, or to the machine
 *   name for both parts. It is also the answer to the 'GitHub repository'
 *   prompt.
 * - EDDY_GITHUB_TOKEN: The GitHub token of the repository setup. The
 *   'Configure the GitHub repository' prompt shows only when it is set.
 * - INSTALL_GITHUB_API_URL, INSTALL_GITHUB_URL: The GitHub REST API URL and
 *   the URL git pushes to. Default to GitHub.com.
 * - INSTALL_TEMPLATE_ARCHIVE: The '.tar.gz' archive that an installer in an
 *   empty directory downloads, as a URL or a path. Defaults to the archive in
 *   'TEMPLATE_ARCHIVE_URL', or to the GitHub archive of the version in
 *   'TEMPLATE_VERSION'.
 * - INSTALL_TEMPLATE_ARCHIVE_SHA256: The SHA-256 checksum that the archive in
 *   'INSTALL_TEMPLATE_ARCHIVE' must match.
 * - INSTALL_DOWNLOADED: Set to '1' by an installer that downloaded the
 *   template, for the installer of the template, which then draws no intro.
 * - INSTALL_BOOTSTRAP: Set by an installer that downloaded the template to its
 *   own path in the template directory, which a first commit leaves out.
 *
 * Usage, from the root of a copy of the template:
 * @code
 * php .eddy/installer/install.php
 * php .eddy/installer/install.php github
 * php .eddy/installer/install.php --help
 * php .eddy/installer/install.php --version
 * @endcode
 */

declare(strict_types=1);

/**
 * The template version, as 'git describe' output.
 *
 * '.gitattributes' marks this file 'export-subst', so 'git archive' expands
 * the placeholder to the tag of the archived commit, or to a commit after a
 * tag, such as '5.0.0-3-g1a2b3c4'. A copy that no archive produced keeps the
 * placeholder. Git expands every placeholder up to the next dollar sign, so
 * no other text in this file may start one.
 */
const TEMPLATE_VERSION = '$Format:%(describe:tags=true)$';

/**
 * The URL of the template archive of a release.
 *
 * The installer release workflow replaces the placeholder with the archive
 * that it publishes. A copy that no release stamped keeps it.
 */
const TEMPLATE_ARCHIVE_URL = '__EDDY_TEMPLATE_ARCHIVE_URL__';

/**
 * The SHA-256 checksum of the archive in 'TEMPLATE_ARCHIVE_URL'.
 *
 * The installer release workflow stamps it with the URL.
 */
const TEMPLATE_ARCHIVE_SHA256 = '__EDDY_TEMPLATE_ARCHIVE_SHA256__';

/**
 * The checksum files that a release publishes to verify the installer.
 *
 * The GPG verification downloads them next to the installer, so they do not
 * count against an empty directory.
 */
const RELEASE_CHECKSUM_FILES = ['SHA256SUMS', 'SHA256SUMS.asc'];

/**
 * The path of the installer in a copy of the template, from its root.
 */
const TEMPLATE_INSTALLER = '.eddy/installer/install.php';

/**
 * The name that the dev container holds between 2 install steps.
 *
 * 'install_devcontainer()' writes it in place of the template name, and
 * 'install_extension()' replaces it after the generic replacements.
 */
const DEVCONTAINER_NAME_TOKEN = '__EDDY_DEVCONTAINER_NAME__';

/**
 * The image that the dev container names, with its tag and any digest.
 */
const DEVCONTAINER_IMAGE_PATTERN = '#ghcr\.io/drevops/eddy-devcontainer-php[\d.]+:(?<tag>[^"@\s]+)(?:@sha256:[0-9a-f]{64})?#';

/**
 * The variable that holds the token of the GitHub repository setup.
 */
const GITHUB_TOKEN_VARIABLE = 'EDDY_GITHUB_TOKEN';

/**
 * The ID of the GitHub Actions app, which reports the checks of a workflow.
 */
const GITHUB_ACTIONS_APP_ID = 15368;

/**
 * The IDs of the maintain and admin repository roles in a bypass list.
 */
const GITHUB_ROLE_MAINTAIN = 2;
const GITHUB_ROLE_ADMIN = 5;

/**
 * The exception code of a GitHub setting that is skipped rather than failed.
 */
const GITHUB_SKIPPED = 4030;

/**
 * The exception code of a request that the token isn't allowed to send.
 *
 * The setup skips the setting, as for 'GITHUB_SKIPPED', and a dry run reports
 * it as unreadable.
 */
const GITHUB_FORBIDDEN = 4031;

/**
 * The status that a dry run answers a write with, in place of sending it.
 */
const GITHUB_DRY_RUN = -1;

/**
 * The workflows whose pull request jobs the default branch ruleset requires.
 */
const GITHUB_REQUIRED_CHECK_WORKFLOWS = ['.github/workflows/test.yml', '.github/workflows/audit.yml'];

/**
 * The branch filter that matches every major branch, such as '1.x' or '10.x'.
 *
 * GitHub reads '+' as 1 or more of the character before it, so the filter
 * matches only digits before '.x'.
 */
const WORKFLOW_MAJOR_BRANCHES = '[0-9]+.x';

/**
 * The environment that gates the deployment of a version tag.
 */
const GITHUB_RELEASE_ENVIRONMENT = 'release';

/**
 * The environment of the default branch and '.x' branch deployments.
 */
const GITHUB_CANARY_ENVIRONMENT = 'canary';

/**
 * The GitHub patterns that match the major branches, such as '2.x'.
 *
 * Environment policies and rulesets use 'fnmatch' patterns, which have no
 * '+', and '*' there also matches letters, so each pattern names a count of
 * digits, up to 999.
 */
const GITHUB_MAJOR_BRANCH_PATTERNS = ['[0-9].x', '[0-9][0-9].x', '[0-9][0-9][0-9].x'];

/**
 * The branch policy of an environment that allows only the branches it names.
 */
const GITHUB_CUSTOM_BRANCH_POLICY = ['protected_branches' => FALSE, 'custom_branch_policies' => TRUE];

/**
 * The secrets that 'deploy.yml' reads from the deployment environments.
 */
const GITHUB_DEPLOY_SECRETS = ['DEPLOY_SSH_KEY', 'DEPLOY_REMOTE', 'DEPLOY_USER_NAME', 'DEPLOY_USER_EMAIL'];

/**
 * The deploy switch that 'deploy.yml' reads from a repository variable.
 */
const GITHUB_PROCEED_SECRET = 'DEPLOY_PROCEED';

/**
 * The line that ends the report of a failed GitHub setup.
 */
const GITHUB_RETRY = 'To retry, run the github command of the installer: https://eddy.drevops.com/installation#configure-an-existing-project';

// phpcs:disable
// @embed-start class=Prompty version=1.6.2 mode=compact sha256=fcb2201e2fd23bbba7dc9d22f84d31f54bb71f98d7f5295f659a65281e86c31d embedder=9b47d7d35b30cb580a4424df55a07375504e0e7b4da3fb1fc71d05dde6a2bbef
/**
 * 🧙Prompty - Zero-dependency interactive CLI prompt library.
 *
 * Copy the contents of this file directly into your script, preserving
 * this header.
 *
 * @license MIT
 * @see LICENSE file for full license text.
 *
 * Copyright (c) 2026 Alex Skrypnyk
 * https://github.com/AlexSkrypnyk/prompty
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software to deal in it without restriction, including the rights to
 * use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies, subject to the following condition:
 *
 * This notice must be included in all copies of this file, including when
 * used as a part of other files.
 */
// @phpstan-ignore-next-line
class Prompty{protected const ESCAPE_TIMEOUT=50000;protected const NULL_DEVICE=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';protected const DEFAULT_COLUMNS=80;protected const COLUMNS_REFRESH=1;protected const int SPINNER_INTERVAL=80000;protected const int STREAM_WINDOW=5;protected const array RESERVED_CTRL_KEYS=['ctrl-c','ctrl-h','ctrl-i','ctrl-j','ctrl-m'];protected const array NOTE_TYPES=['info','success','warning','error'];protected const WIDE_PATTERN='/[\x{1100}-\x{115F}\x{231A}\x{231B}\x{2329}\x{232A}\x{23E9}-\x{23EC}\x{23F0}\x{23F3}\x{25FD}\x{25FE}\x{2614}\x{2615}'.'\x{2648}-\x{2653}\x{267F}\x{2693}\x{26A1}\x{26AA}\x{26AB}\x{26BD}\x{26BE}\x{26C4}\x{26C5}\x{26CE}\x{26D4}\x{26EA}\x{26F2}\x{26F3}\x{26F5}'.'\x{26FA}\x{26FD}\x{2705}\x{270A}\x{270B}\x{2728}\x{274C}\x{274E}\x{2753}-\x{2755}\x{2757}\x{2795}-\x{2797}\x{27B0}\x{27BF}\x{2B1B}\x{2B1C}'.'\x{2B50}\x{2B55}\x{2E80}-\x{303E}\x{3041}-\x{33FF}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{A000}-\x{A4CF}\x{A960}-\x{A97F}\x{AC00}-\x{D7A3}'.'\x{F900}-\x{FAFF}\x{FE0F}\x{FE10}-\x{FE19}\x{FE30}-\x{FE6F}\x{FF00}-\x{FF60}\x{FFE0}-\x{FFE6}\x{1F004}\x{1F0CF}\x{1F18E}\x{1F191}-\x{1F19A}'.'\x{1F1E6}-\x{1F1FF}\x{1F200}-\x{1F251}\x{1F300}-\x{1F64F}\x{1F680}-\x{1F6FF}\x{1F7E0}-\x{1F7EB}\x{1F90C}-\x{1F9FF}\x{1FA70}-\x{1FAFF}'.'\x{20000}-\x{3FFFD}]/u';protected const ESCAPE_PATTERN='/\033(?:\[[0-?]*[ -\/]*[@-~]|[\]PX^_][^\007\033]*(?:\007|\033\\\\)?)/';protected const LONE_C1_PATTERN='/([\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})|[\x80-\x9F]/';public const VERSION='1.6.2';protected static?self $L=NULL;protected static bool $k=FALSE;protected static?\Closure $P=NULL;protected?string $l=NULL;protected array $c=[];protected array $o=[];protected?array $m=NULL;protected bool $i=FALSE;protected int $y=0;protected array $p=[];protected array $E=[];protected array $I=[];protected?string $t=NULL;protected?int $z=NULL;protected $J;protected array $u=['bar'=>'│','completed'=>'◆','active'=>'◇','intro'=>'┌','outro'=>'└','section'=>'├','pointer'=>'❯','radio_on'=>'●','radio_off'=>'○','check_on'=>'◼','check_off'=>'◻','hint_arrow'=>'↳','error'=>'▲','scroll_up'=>'↑','scroll_down'=>'↓','success'=>'✓','spinner'=>'◒◐◓◑','ellipsis'=>'…','box_top_left'=>'┌','box_top_right'=>'┐','box_bottom_left'=>'└','box_bottom_right'=>'┘','box_horizontal'=>'─','box_vertical'=>'│','box_cross'=>'┼','box_top_tee'=>'┬','box_bottom_tee'=>'┴','box_left_tee'=>'├','box_right_tee'=>'┤','legend_vertical'=>'↑↓','legend_horizontal'=>'←→','legend_separator'=>'·','note_info'=>'●','note_success'=>'✓','note_warning'=>'▲','note_error'=>'✕',];protected array $v=['bar'=>'|','completed'=>'+','active'=>'o','intro'=>'#','outro'=>'#','section'=>'#','pointer'=>'>','radio_on'=>'(*)','radio_off'=>'( )','check_on'=>'[x]','check_off'=>'[ ]','hint_arrow'=>'-->','error'=>'!','scroll_up'=>'^','scroll_down'=>'v','success'=>'+','spinner'=>'|/-\\','ellipsis'=>'...','box_top_left'=>'+','box_top_right'=>'+','box_bottom_left'=>'+','box_bottom_right'=>'+','box_horizontal'=>'-','box_vertical'=>'|','box_cross'=>'+','box_top_tee'=>'+','box_bottom_tee'=>'+','box_left_tee'=>'+','box_right_tee'=>'+','legend_vertical'=>'up/down','legend_horizontal'=>'left/right','legend_separator'=>'-','note_info'=>'*','note_success'=>'+','note_warning'=>'!','note_error'=>'x',];protected array $a;protected array $d=['reset'=>"\033[0m",'dim'=>"\033[2m",'dim_italic'=>"\033[2;3m",'cyan'=>"\033[36m",'green'=>"\033[32m",'red'=>"\033[31m",'gray'=>"\033[90m",'bold'=>"\033[1m",'white'=>"\033[37m",'yellow'=>"\033[33m",'blue'=>"\033[34m",'italic'=>"\033[3m",'underline'=>"\033[4m",'note_info'=>"\033[34m",'note_success'=>"\033[32m",'note_warning'=>"\033[33m",'note_error'=>"\033[31m",'input_default'=>"\033[2m",'input_cursor'=>"\033[36;7m",];protected array $q;protected array $b=['indent'=>'  ','hint_indent'=>'    ','hint_cont'=>'      ',];protected array $w=['yes'=>'Yes','no'=>'No','cancelled'=>'(cancelled)','none'=>'None','separator'=>'/','more'=>'more','required'=>'Required.','done'=>'Done','failed'=>'Failed','line'=>'line','lines'=>'lines','step_total'=>'(%d/%d)','legend_move'=>'move','legend_toggle'=>'toggle','legend_enter'=>'enter confirm','legend_space'=>'space toggle','legend_type'=>'type to filter','legend_yes_no'=>'y/n choose','legend_any_key'=>'any key continue','legend_continue'=>'enter continue','legend_back'=>'back',];protected?bool $x=NULL;protected?bool $n=NULL;protected string $A='PROMPTY_';protected array $B=['1','true','yes'];protected array $C=['0','false','no'];protected $h;protected bool $e=TRUE;protected int $D=0;protected int $r=0;protected bool $F=FALSE;protected string $s='ctrl-u';protected?int $Q=NULL;protected?int $M=NULL;protected float $R=0.0;protected?bool $S=NULL;protected array $g=[];protected?int $K=NULL;protected array $G=[];protected?string $H=NULL;protected \WeakMap $N;protected function __construct(){$a=$this;$a->N=new \WeakMap();if($a->x===NULL){$c=getenv('LANG')?:getenv('LC_ALL')?:getenv('LC_CTYPE')?:setlocale(LC_CTYPE,'0')?:'';$a->x=stripos($c,'utf')!==FALSE;}$a->q=$a->d;if($a->n===NULL){$b=getenv('NO_COLOR');$a->n=($b!==FALSE&&$b!=='')||getenv('TERM')==='dumb'?FALSE:TRUE;}$a->bh();}protected static function h():static{if(!static::$L instanceof Prompty){static::$L=new static();}return static::$L;}protected function bh():void{$a=$this;$a->a=$a->x?$a->u:$a->v;$a->d=$a->n?$a->q:array_fill_keys(array_keys($a->q),'');}protected function dq():array{$a=$this;return['symbols_unicode'=>$a->u,'symbols_ascii'=>$a->v,'colors'=>$a->q,'spacing'=>$a->b,'labels'=>$a->w,'unicode'=>$a->x,'ansi'=>$a->n,'env_prefix'=>$a->A,'truthy'=>$a->B,'falsy'=>$a->C,'output'=>$a->h,'interactive'=>$a->e,'scroll'=>$a->D,'width'=>$a->r,'legend'=>$a->F,'back_key'=>$a->s,];}protected function dr(array $b):void{$a=$this;$a->u=$b['symbols_unicode'];$a->v=$b['symbols_ascii'];$a->q=$b['colors'];$a->b=$b['spacing'];$a->w=$b['labels'];$a->x=$b['unicode'];$a->n=$b['ansi'];$a->A=$b['env_prefix'];$a->B=$b['truthy'];$a->C=$b['falsy'];$a->h=$b['output'];$a->e=$b['interactive'];$a->D=$b['scroll'];$a->r=$b['width'];$a->F=$b['legend'];$a->s=$b['back_key'];$a->bh();}public static function configure(?array $symbols_unicode=NULL,?array $symbols_ascii=NULL,?array $colors=NULL,?array $spacing=NULL,?array $labels=NULL,?bool $unicode=NULL,?bool $ansi=NULL,?string $env_prefix=NULL,?array $truthy=NULL,?array $falsy=NULL,mixed $output=NULL,bool|string|null $interactive=NULL,?int $scroll=NULL,?int $width=NULL,?bool $legend=NULL,?string $back_key=NULL,):void{$f=$symbols_unicode;$g=$symbols_ascii;$d=$colors;$h=$spacing;$b=$labels;$n=$env_prefix;$i=$truthy;$j=$falsy;$c=$interactive;$k=$scroll;$e=$width;$l=$back_key;$a=static::h();if($f!==NULL){$a->ah('symbols_unicode',$f,$a->u);}if($g!==NULL){$a->ah('symbols_ascii',$g,$a->v);}if($d!==NULL){$a->ah('colors',$d,$a->q);}if($h!==NULL){$a->ah('spacing',$h,$a->b);}if($b!==NULL){$a->ah('labels',$b,$a->w);if(isset($b['step_total'])){$a->ds($b['step_total']);}}if($i!==NULL){$a->ca('truthy',$i);}if($j!==NULL){$a->ca('falsy',$j);}$m=$output!==NULL?$a->dt($output):NULL;if(is_string($c)&&$c!=='auto'){throw new \InvalidArgumentException(sprintf('Interactive "%s" for "interactive" is not valid. Use TRUE to read input, FALSE to answer without reading it, or "auto" to read input only when STDIN is a terminal.',$c));}if($k!==NULL){$a->bi($k,'scroll');}if($e!==NULL&&$e<0){throw new \InvalidArgumentException(sprintf('Width %d for "width" is not valid. Use 0 to detect the terminal width, or the number of columns to wrap to.',$e));}if($l!==NULL){$a->du($l);}if($f!==NULL){$a->u=array_replace($a->u,$f);}if($g!==NULL){$a->v=array_replace($a->v,$g);}if($d!==NULL){$a->q=array_replace($a->q,$d);$a->d=array_replace($a->d,$d);}if($h!==NULL){$a->b=array_replace($a->b,$h);}if($b!==NULL){$a->w=array_replace($a->w,$b);}if($unicode!==NULL){$a->x=$unicode;}if($ansi!==NULL){$a->n=$ansi;}if($n!==NULL){$a->A=$n;}if($i!==NULL){$a->B=$i;}if($j!==NULL){$a->C=$j;}if($m!==NULL){$a->h=$m;}if($c!==NULL){$a->e=is_string($c)?$a->dv():$c;}if($k!==NULL){$a->D=$k;}if($e!==NULL){$a->r=$e;}if($legend!==NULL){$a->F=$legend;}if($l!==NULL){$a->s=$l;}$a->bh();}public static function config():array{$a=static::h();return['symbols_unicode'=>$a->u,'symbols_ascii'=>$a->v,'symbols'=>$a->a,'colors'=>$a->d,'spacing'=>$a->b,'labels'=>$a->w,'unicode'=>$a->x,'ansi'=>$a->n,'env_prefix'=>$a->A,'truthy'=>$a->B,'falsy'=>$a->C,'output'=>$a->h,'interactive'=>$a->e,'scroll'=>$a->D,'width'=>$a->r,'legend'=>$a->F,'back_key'=>$a->s,];}public static function results():array{return static::h()->c;}public static function isDrawn(\Throwable $throwable):bool{return isset(static::h()->N[$throwable]);}public static function version():string{return str_starts_with(static::VERSION,'__')?'development':static::VERSION;}public static function flow():PromptyFlow{return new PromptyFlow(static::dw(...));}public static function text(string $label,string $default='',string $placeholder='',string $description='',string $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string $required=FALSE,?callable $validate=NULL,?array $ctx=NULL,):?string{$i=$label;$j=$default;$r=$placeholder;$n=$description;$w=$transform;$x=$required;$y=$validate;$a=static::h();$ctx??=['depth'=>0,'is_last'=>FALSE,'open'=>[],];$p=!static::$k;$v=$ctx['results']??[];$q=$i;$j=$a->ai($ctx,$j,is_string(...));$j=$a->c($j);$r=$a->c($r);$t=$discovered??$ctx['discovered']??NULL;$e=NULL;$d=$ctx['depth']??0;$c=$ctx['open']??[];$i=$a->w($i,$ctx);if($t!==NULL||!$a->e){$e=trim($a->c((string)$t));if($e===''){$e=$j;}$e=$a->c($a->z($q,$w,$e));$a->aj($t!==NULL?'Discovered':'Default',$q,$x,$y,$e,$v,fn(string $f):array=>$a->ak($i,$e,$f,$d,$c));}if($p&&$a->e){$a->x();}if($e!==NULL){$c=$a->m($e,$c);$a->e($a->s($i,$e,$d,$c));if($p){$a->i();}return $e;}$u=function(string $g,string $h,bool $k,?string $f)use($a,$i,$r,$n,$help,$d,$c):array{$l=$a->cb($g,$h,$k,$r);if($d===0){$b=$a->j($i,'active','cyan');$b=array_merge($b,$n!==''?$a->o($n):[$a->a()]);$b=array_merge($b,$a->k($a->a().$a->b['indent'],$l,$a->a().$a->b['indent']));$b=array_merge($b,$a->p($f));$b=array_merge($b,$a->n($help));$b=array_merge($b,$a->q('text'));$b[]=$a->a();return $b;}$s=$a->f($d,$c);$b=$a->j($i,'active','cyan',$d,$c);$b=array_merge($b,$n!==''?$a->o($n,$d,$c):[$a->a().$s]);$b=array_merge($b,$a->k($a->a().$s,$l,$a->a().$s));$b=array_merge($b,$a->p($f,$d,$c));$b=array_merge($b,$a->n($help,$d,$c));$b=array_merge($b,$a->q('text',$d,$c));$b[]=$a->a().$s;return $b;};$g=$j;$h='';$k=$j!==''&&!is_string($ctx['previous']??NULL);$f=NULL;$m=$a->e($u($g,$h,$k,$f));while(TRUE){$o=$a->aa();if($a->ab($o)){return NULL;}if($a->ac($o)){$a->g($m,$a->al($i,$g.$h,$d,$c));if($p){$a->i();}return NULL;}if($o==='enter'){$z=$a->c($g.$h);$l=$a->c($a->z($q,$w,$z));$f=$a->ad($q,$x,$y,$l,$v);if($f===NULL){$a->am($z);$c=$a->m($l,$c);$a->g($m,$a->s($i,$l,$d,$c));if($p){$a->i();}return $l;}$m=$a->g($m,$u($g,$h,$k,$f));continue;}$A=$g.$h;[$g,$h]=$a->cc($o,$g,$h,$k);if($a->cd($o)){$k=FALSE;}if($g.$h!==$A){$f=NULL;}$m=$a->g($m,$u($g,$h,$k,$f));}}public static function select(string $label,array $options=[],string $default='',string $description='',array $hints=[],?int $scroll=NULL,string $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string $required=FALSE,?callable $validate=NULL,?array $ctx=NULL,):?string{$e=$label;$g=$options;$x=$default;$s=$description;$H=$transform;$I=$required;$J=$validate;$a=static::h();$ctx??=['depth'=>0,'is_last'=>FALSE,'open'=>[],];$v=!static::$k;$w=$e;$a->bj($e,$g);$x=$a->ai($ctx,$x,fn(mixed $F):bool=>is_string($F)&&array_key_exists($F,$g));$B=$x===''?NULL:$a->bk('Default',$e,$x,$g);$C=$discovered??$ctx['discovered']??NULL;$h=$C===NULL?NULL:$a->bk('Discovered',$e,$C,$g);$p=$a->au($e,$scroll,count($g));$G=$ctx['results']??[];if($h===NULL&&!$a->e){$h=$B??$a->an($g)[0];}$f=$ctx['depth']??0;$d=$ctx['open']??[];$e=$a->w($e,$ctx);if($h!==NULL){$h=$a->z($w,$H,$h);$a->aj($C!==NULL?'Discovered':'Default',$w,$I,$J,$h,$G,fn(string $i):array=>$a->ak($e,$a->av($h,$g),$i,$f,$d));}if($v&&$a->e){$a->x();}$y=$a->an($g);$n=array_map($a->c(...),array_values($g));$r=array_map(fn(string $l)=>$hints[$l]??'',$y);if($h!==NULL){$d=$a->m($h,$d);$a->e($a->s($e,$a->av($h,$g),$f,$d));if($v){$a->i();}return $h;}$D=function(int $c,int $m,?string $i)use($a,$e,$n,$s,$r,$help,$p,$f,$d):array{$K=array_slice($n,$m,$p,TRUE);$k=[];if($f===0){$b=$a->j($e,'active','cyan');$b=array_merge($b,$s!==''?$a->o($s):[$a->a()]);foreach($K as $o=>$t){$j=$o===$c;$u=$a->b($a->a[$j?'radio_on':'radio_off'],$j?'green':'dim');$E=$j?$t:$a->b($t,'dim');$k=array_merge($k,$a->k($a->a().$a->r($j).$u.' ',$E,$a->a().$a->t($a->r(FALSE).$u.' ')));if($j&&($r[$o]??'')!==''){$k=array_merge($k,$a->aw($r[$o]));}}$b=array_merge($b,$a->ae($k,$m,$p,count($n)));$b=array_merge($b,$a->p($i));$b=array_merge($b,$a->n($help));$b=array_merge($b,$a->q('select'));$b[]=$a->a();return $b;}$z=$a->f($f,$d);$b=$a->j($e,'active','cyan',$f,$d);$b=array_merge($b,$s!==''?$a->o($s,$f,$d):[$a->a().$z]);foreach($K as $o=>$t){$j=$o===$c;$u=$a->b($a->a[$j?'radio_on':'radio_off'],$j?'green':'dim');$E=$j?$t:$a->b($t,'dim');$k=array_merge($k,$a->k($a->a().$z.$a->r($j).$u.' ',$E,$a->a().$z.$a->t($a->r(FALSE).$u.' ')));if($j&&($r[$o]??'')!==''){$k=array_merge($k,$a->aw($r[$o],$f,$d));}}$b=array_merge($b,$a->ae($k,$m,$p,count($n),$f,$d));$b=array_merge($b,$a->p($i,$f,$d));$b=array_merge($b,$a->n($help,$f,$d));$b=array_merge($b,$a->q('select',$f,$d));$b[]=$a->a().$z;return $b;};$c=0;if($B!==NULL){$c=(int)array_search($B,$y,TRUE);}$i=NULL;$m=$a->ao(0,$c,$p);$q=$a->e($D($c,$m,$i));while(TRUE){$l=$a->aa();if($a->ab($l)){return NULL;}if($a->ac($l)){$a->g($q,$a->al($e,$n[$c],$f,$d));if($v){$a->i();}return NULL;}if($l==='enter'){$A=$a->z($w,$H,$y[$c]);$i=$a->ad($w,$I,$J,$A,$G);if($i===NULL){$a->am($y[$c]);$d=$a->m($A,$d);$a->g($q,$a->s($e,$a->av($A,$g),$f,$d));if($v){$a->i();}return $A;}$q=$a->g($q,$D($c,$m,$i));continue;}$L=$c;if($l==='up'||$l==='left'){$c=($c-1+count($n))%count($n);}elseif($l==='down'||$l==='right'){$c=($c+1)%count($n);}if($c!==$L){$i=NULL;}$m=$a->ao($m,$c,$p);$q=$a->g($q,$D($c,$m,$i));}}public static function multiselect(string $label,array $options=[],array $default=[],string $description='',array $hints=[],?int $scroll=NULL,string|\Closure $order='options',string $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string $required=FALSE,?callable $validate=NULL,?array $ctx=NULL,):?array{$e=$label;$h=$options;$G=$default;$y=$description;$H=$order;$L=$transform;$M=$required;$N=$validate;$a=static::h();$ctx??=['depth'=>0,'is_last'=>FALSE,'open'=>[],];$B=!static::$k;$p=$e;$u=$discovered??$ctx['discovered']??NULL;if(is_scalar($u)){$u=explode(',',(string)$u);}$a->bj($e,$h);$G=$a->ai($ctx,$G,fn(mixed $C):bool=>is_array($C)&&array_is_list($C)&&$C===array_values(array_filter($C,fn(mixed $f):bool=>is_string($f)&&array_key_exists($f,$h))));$q=$a->ce('Default',$e,$G,$h);$i=$u===NULL?NULL:$a->ce('Discovered',$e,$u,$h);$r=$a->au($e,$scroll,count($h));$a->dx($H,$e);$K=$ctx['results']??[];if($i===NULL&&!$a->e){$i=$q;}$g=$ctx['depth']??0;$d=$ctx['open']??[];$e=$a->w($e,$ctx);if($i!==NULL){$i=$a->bl($p,$i,$H,$h,$q);$i=$a->cf($p,$L,$i);$a->aj($u!==NULL?'Discovered':'Default',$p,$M,$N,$i,$K,fn(string $j):array=>$a->ak($e,$a->bm($i,$h),$j,$g,$d));}if($B&&$a->e){$a->x();}$v=$a->an($h);$s=array_map($a->c(...),array_values($h));$x=array_map(fn(string $f)=>$hints[$f]??'',$v);if($i!==NULL){$d=$a->m($i,$d);$a->e($a->s($e,$a->bm($i,$h),$g,$d));if($B){$a->i();}return $i;}$I=function(int $c,array $k,int $m,?string $j)use($a,$e,$s,$y,$x,$help,$r,$g,$d):array{$O=array_slice($s,$m,$r,TRUE);$l=[];if($g===0){$b=$a->j($e,'active','cyan');$b=array_merge($b,$y!==''?$a->o($y):[$a->a()]);foreach($O as $n=>$z){$t=$k[$n]??FALSE;$o=$n===$c;$A=$a->b($a->a[$t?'check_on':'check_off'],$o||$t?'green':'dim');$J=$o||$t?$z:$a->b($z,'dim');$l=array_merge($l,$a->k($a->a().$a->r($o).$A.' ',$J,$a->a().$a->t($a->r(FALSE).$A.' ')));if($o&&($x[$n]??'')!==''){$l=array_merge($l,$a->aw($x[$n]));}}$b=array_merge($b,$a->ae($l,$m,$r,count($s)));$b=array_merge($b,$a->p($j));$b=array_merge($b,$a->n($help));$b=array_merge($b,$a->q('multiselect'));$b[]=$a->a();return $b;}$D=$a->f($g,$d);$b=$a->j($e,'active','cyan',$g,$d);$b=array_merge($b,$y!==''?$a->o($y,$g,$d):[$a->a().$D]);foreach($O as $n=>$z){$t=$k[$n]??FALSE;$o=$n===$c;$A=$a->b($a->a[$t?'check_on':'check_off'],$o||$t?'green':'dim');$J=$o||$t?$z:$a->b($z,'dim');$l=array_merge($l,$a->k($a->a().$D.$a->r($o).$A.' ',$J,$a->a().$D.$a->t($a->r(FALSE).$A.' ')));if($o&&($x[$n]??'')!==''){$l=array_merge($l,$a->aw($x[$n],$g,$d));}}$b=array_merge($b,$a->ae($l,$m,$r,count($s),$g,$d));$b=array_merge($b,$a->p($j,$g,$d));$b=array_merge($b,$a->n($help,$g,$d));$b=array_merge($b,$a->q('multiselect',$g,$d));$b[]=$a->a().$D;return $b;};$c=0;if($r<count($v)&&$q!==[]){$c=(int)array_search($a->bl($p,$q,'options',$h,[])[0],$v,TRUE);}$k=array_map(fn(string $f):bool=>in_array($f,$q,TRUE),$v);$E=$q;$j=NULL;$m=$a->ao(0,$c,$r);$w=$a->e($I($c,$k,$m,$j));while(TRUE){$f=$a->aa();if($a->ab($f)){return NULL;}if($a->ac($f)){$a->g($w,$a->al($e,'',$g,$d));if($B){$a->i();}return NULL;}if($f==='enter'){$P=$a->bl($p,$E,$H,$h,$q);$F=$a->cf($p,$L,$P);$j=$a->ad($p,$M,$N,$F,$K);if($j===NULL){$a->am($P);$d=$a->m($F,$d);$a->g($w,$a->s($e,$a->bm($F,$h),$g,$d));if($B){$a->i();}return $F;}$w=$a->g($w,$I($c,$k,$m,$j));continue;}$Q=$k;if($f==='space'){$k[$c]=!$k[$c];$E=array_values(array_diff($E,[$v[$c]]));if($k[$c]){$E[]=$v[$c];}}elseif($f==='up'||$f==='left'){$c=($c-1+count($s))%count($s);}elseif($f==='down'||$f==='right'){$c=($c+1)%count($s);}if($k!==$Q){$j=NULL;}$m=$a->ao($m,$c,$r);$w=$a->g($w,$I($c,$k,$m,$j));}}public static function suggest(string $label,array|\Closure $options=[],string $default='',string $placeholder='',string $description='',?int $scroll=NULL,string $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string $required=FALSE,?callable $validate=NULL,?array $ctx=NULL,):?string{$f=$label;$x=$options;$p=$default;$y=$placeholder;$u=$description;$A=$scroll;$E=$transform;$F=$required;$G=$validate;$a=static::h();$ctx??=['depth'=>0,'is_last'=>FALSE,'open'=>[],];$v=!static::$k;$D=$ctx['results']??[];$w=$f;if(is_array($x)){$a->bj($f,$x);}$a->bi($A??$a->D,$f);$p=$a->ai($ctx,$p,is_string(...));$p=$a->c($p);$y=$a->c($y);$B=$discovered??$ctx['discovered']??NULL;$i=NULL;$g=$ctx['depth']??0;$e=$ctx['open']??[];$f=$a->w($f,$ctx);if($B!==NULL||!$a->e){$i=trim($a->c((string)$B));if($i===''){$i=$p;}$i=$a->c($a->z($w,$E,$i));$a->aj($B!==NULL?'Discovered':'Default',$w,$F,$G,$i,$D,fn(string $j):array=>$a->ak($f,$i,$j,$g,$e));}if($v&&$a->e){$a->x();}if($i!==NULL){$e=$a->m($i,$e);$a->e($a->s($f,$i,$g,$e));if($v){$a->i();}return $i;}$C=function(string $h,string $k,bool $q,array $d,?int $c,int $l,int $m,?string $j)use($a,$f,$y,$u,$help,$g,$e):array{$n=$a->cb($h,$k,$q,$y);$r=$g>0?$a->f($g,$e):'';$z=[];foreach(array_slice($d,$l,$m,TRUE)as $K=>$H){$I=$K===$c;$L=$a->a().$r.$a->r($I);$z=array_merge($z,$a->k($L,$I?$H:$a->b($H,'dim'),$a->a().$r.$a->t($a->r(FALSE))));}if($g===0){$b=$a->j($f,'active','cyan');$b=array_merge($b,$u!==''?$a->o($u):[$a->a()]);$b=array_merge($b,$a->k($a->a().$a->b['indent'],$n,$a->a().$a->b['indent']));$b=array_merge($b,$a->ae($z,$l,$m,count($d)));$b=array_merge($b,$a->p($j));$b=array_merge($b,$a->n($help));$b=array_merge($b,$a->q('suggest'));$b[]=$a->a();return $b;}$b=$a->j($f,'active','cyan',$g,$e);$b=array_merge($b,$u!==''?$a->o($u,$g,$e):[$a->a().$r]);$b=array_merge($b,$a->k($a->a().$r,$n,$a->a().$r));$b=array_merge($b,$a->ae($z,$l,$m,count($d),$g,$e));$b=array_merge($b,$a->p($j,$g,$e));$b=array_merge($b,$a->n($help,$g,$e));$b=array_merge($b,$a->q('suggest',$g,$e));$b[]=$a->a().$r;return $b;};$h=$p;$k='';$q=$p!==''&&!is_string($ctx['previous']??NULL);$d=$a->cg($x,$h);$m=$a->au($f,$A,count($d));$c=NULL;$l=0;$j=NULL;$s=$a->e($C($h,$k,$q,$d,$c,$l,$m,$j));while(TRUE){$o=$a->aa();if($a->ab($o)){return NULL;}if($a->ac($o)){$a->g($s,$a->al($f,$c!==NULL?$d[$c]:$h.$k,$g,$e));if($v){$a->i();}return NULL;}if($o==='enter'){$t=$a->c($h.$k);$n=$c!==NULL?$d[$c]:$t;$n=$a->c($a->z($w,$E,$n));$j=$a->ad($w,$F,$G,$n,$D);if($j===NULL){$a->am($c!==NULL?$d[$c]:$t);$e=$a->m($n,$e);$a->g($s,$a->s($f,$n,$g,$e));if($v){$a->i();}return $n;}$s=$a->g($s,$C($h,$k,$q,$d,$c,$l,$m,$j));continue;}$J=$h.$k;$M=$c;if($o==='down'&&$d!==[]){$c=$c===NULL?0:($c+1<count($d)?$c+1:NULL);}elseif($o==='up'&&$d!==[]){$c=$c===NULL?count($d)-1:($c>0?$c-1:NULL);}else{[$h,$k]=$a->cc($o,$h,$k,$q);}if($a->cd($o)){$q=FALSE;}$t=$h.$k;if($t!==$J||$a->bn($o)!==NULL){$d=$a->cg($x,$t);$m=$a->au($f,$A,count($d));$c=NULL;$l=0;}elseif($c!==NULL){$l=$a->ao($l,$c,$m);}if($t!==$J||$c!==$M){$j=NULL;}$s=$a->g($s,$C($h,$k,$q,$d,$c,$l,$m,$j));}}public static function confirm(string $label,bool $default=TRUE,string $description='',bool $cancel_on_no=FALSE,string $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string $required=FALSE,?callable $validate=NULL,?array $ctx=NULL,):?bool{$g=$label;$p=$default;$l=$description;$x=$cancel_on_no;$u=$transform;$v=$required;$w=$validate;$a=static::h();$ctx??=['depth'=>0,'is_last'=>FALSE,'open'=>[],];$n=!static::$k;$o=$g;$z=$ctx['truthy']??$a->B;$A=$ctx['falsy']??$a->C;$p=$a->ai($ctx,$p,is_bool(...));$r=$discovered??$ctx['discovered']??NULL;$d=$r===NULL?NULL:$a->dy($g,$r,$z,$A);$t=$ctx['results']??[];if($d===NULL&&!$a->e){$d=$p;}$e=$ctx['depth']??0;$c=$ctx['open']??[];$g=$a->w($g,$ctx);if($d!==NULL){$d=$a->ch($o,$u,$d);$a->aj($r!==NULL?'Discovered':'Default',$o,$v,$w,$d,$t,fn(string $h):array=>$a->ak($g,$d?$a->d('yes'):$a->d('no'),$h,$e,$c));}if($n&&$a->e){$a->x();}if($d!==NULL){$k=$x&&!$d;$c=$k?$c:$a->m($d,$c);$a->e($a->s($g,$d?$a->d('yes'):$a->d('no'),$e,$c));if($n){$a->i();}return $k?NULL:$d;}$s=function(bool $B,?string $h)use($a,$g,$l,$help,$e,$c):array{$y=$B?$a->b($a->a['radio_on'],'green').' '.$a->d('yes').' '.$a->b($a->d('separator'),'dim').' '.$a->b($a->a['radio_off'],'dim').' '.$a->b($a->d('no'),'dim'):$a->b($a->a['radio_off'],'dim').' '.$a->b($a->d('yes'),'dim').' '.$a->b($a->d('separator'),'dim').' '.$a->b($a->a['radio_on'],'green').' '.$a->d('no');if($e===0){$b=$a->j($g,'active','cyan');$b=array_merge($b,$l!==''?$a->o($l):[$a->a()]);$b=array_merge($b,$a->k($a->a().$a->b['indent'],$y,$a->a().$a->b['indent']));$b=array_merge($b,$a->p($h));$b=array_merge($b,$a->n($help));$b=array_merge($b,$a->q('confirm'));$b[]=$a->a();return $b;}$q=$a->f($e,$c);$b=$a->j($g,'active','cyan',$e,$c);$b=array_merge($b,$l!==''?$a->o($l,$e,$c):[$a->a().$q]);$b=array_merge($b,$a->k($a->a().$q,$y,$a->a().$q));$b=array_merge($b,$a->p($h,$e,$c));$b=array_merge($b,$a->n($help,$e,$c));$b=array_merge($b,$a->q('confirm',$e,$c));$b[]=$a->a().$q;return $b;};$f=$p;$h=NULL;$j=$a->e($s($f,$h));while(TRUE){$i=$a->aa();if($a->ab($i)){return NULL;}if($a->ac($i)){$a->g($j,$a->al($g,$f?$a->d('yes'):$a->d('no'),$e,$c));if($n){$a->i();}return NULL;}if($i==='enter'){$m=$a->ch($o,$u,$f);$h=$a->ad($o,$v,$w,$m,$t);if($h===NULL){$a->am($f);$k=$x&&!$m;$c=$k?$c:$a->m($m,$c);$a->g($j,$a->s($g,$m?$a->d('yes'):$a->d('no'),$e,$c));if($n){$a->i();}return $k?NULL:$m;}$j=$a->g($j,$s($f,$h));continue;}$C=$f;if(in_array($i,['left','right','up','down','tab'],TRUE)){$f=!$f;}elseif($i==='y'||$i==='Y'){$f=TRUE;}elseif($i==='n'||$i==='N'){$f=FALSE;}if($f!==$C){$h=NULL;}$j=$a->g($j,$s($f,$h));}}public static function pause(string $label,string $description='',string $help='',bool $enter_only=FALSE,bool $erase=FALSE,?array $ctx=NULL,):?bool{$e=$label;$l=$description;$m=$enter_only;$a=static::h();$ctx??=['depth'=>0,'is_last'=>FALSE,'open'=>[],];$i=!static::$k;$b=$ctx['depth']??0;$c=$ctx['open']??[];$e=$a->w($e,$ctx);$j=function(int $f)use($a,$e,$erase,$b,$c):bool{$c=$a->m(TRUE,$c);if($erase){$a->ax($f);return TRUE;}$k=$a->j($e,'completed','cyan',$b,$c);$k[]=$a->a().($b>0?$a->f($b,$c):'');$a->g($f,$k);return TRUE;};if(!$a->e){return $j(0);}if($i){$a->x();}$h=$b>0?$a->f($b,$c):'';$n=$a->a().($b>0?$h:$a->b['indent']);$d=$a->j($e,'active','cyan',$b,$c);$d=array_merge($d,$l!==''?array_slice($a->o($l,$b,$c),0,-1):[]);$d=array_merge($d,$a->n($help,$b,$c));$d=array_merge($d,$a->q($m?'pause_enter':'pause',$b,$c));$d[]=$a->a().$h;$f=$a->e($d);try{while(TRUE){$g=$a->aa(is_asking:FALSE);if($a->ab($g)){return NULL;}if($a->ac($g)){$a->g($f,[...$a->j($e,'active','red',$b,$c),$n.$a->b($a->d('cancelled'),'red'),$a->a().$h,]);return NULL;}if($g==='enter'||!$m){$a->dz($g);return $j($f);}}}finally{if($i){$a->i();}}}public static function task(string $label,callable $action,string|callable $hint='',string|callable $success='',string|callable $failure='',bool $stream=FALSE,?array $ctx=NULL,):mixed{$d=$label;$a=static::h();$ctx??=['depth'=>0,'is_last'=>FALSE,'open'=>[],];$k=!static::$k;$i=$d;$l=$ctx['depth']??0;$e=$ctx['open']??[];$d=$a->w($d,$ctx);$g=$a->ea()&&!$a->ay();$m=function(mixed $b,?\Throwable $c=NULL)use($a,$i,$hint,$success,$failure,$e):array{$f=!$c instanceof \Throwable&&$b!==FALSE;$h=$a->ci($i,$f?'success':'failure',$f?$success:$failure,$c??$b);if($h===''&&$c instanceof \Throwable){$h=$c->getMessage();}return['ok'=>$f,'hint'=>!$c instanceof \Throwable||is_string($hint)?$a->ci($i,'hint',$hint,$b):'','details'=>is_array($b)&&array_is_list($b)&&count(array_filter($b,is_string(...)))===count($b)?$b:[],'message'=>$h!==''?$h:$a->d($f?'done':'failed'),'open'=>$c instanceof \Throwable?$e:$a->m($f,$e),];};$n=$a->h;if($g&&$k){$a->cj();}$j=$a->l;if($j!==NULL){$a->ck($j);}try{return $stream?$a->eb($d,$action,$m,$l,$e,$g):$a->ec($d,$action,$m,$l,$e,$g);}finally{if($j!==NULL){$a->cl();}if($g&&$k){$a->af($n,$a->cm(...));}}}public static function note(string $message,string $type='info'):void{$a=static::h();$a->bo($type);$a->e($a->cn($message,$type));}public static function intro(string $message):void{$a=static::h();$a->e($a->co($message));}public static function outro(string $message):void{$a=static::h();$a->e($a->cp($message,!$a->i));}public static function table(array $rows,array $headers=[]):void{$a=static::h();$b=$a->ed($rows,$headers);if($b===[]){return;}$a->e($b);}public static function box(string $content,string $title=''):void{$a=static::h();$a->e($a->ee($content,$title));}public static function output(array $lines):int{static::h()->e($lines);return count($lines);}public static function style(string $text,string...$styles):string{$a=static::h();$b='';foreach($styles as $d){if($d==='reset'||!array_key_exists($d,$a->d)){$f=array_diff(array_keys($a->d),['reset']);throw new \InvalidArgumentException(sprintf('Style "%s" is not valid. Available styles: %s.',$d,implode(', ',$f)));}$b.=$a->d[$d];}if($b===''){return $text;}$g=array_map(function(string $c)use($a,$b):string{if($c===''){return'';}$c=preg_replace_callback('/\033\[[0-9;:]*m/',fn(array $e):string=>$e[0].($a->cq($e[0])?$b:''),$c)??$c;return $b.$c.$a->d['reset'];},explode("\n",$text));return implode("\n",$g);}public static function strip(string $text):string{return static::h()->bp($text);}public static function width(string $text):int{$a=static::h();return max(array_map($a->l(...),explode("\n",$text)));}public static function terminalWidth():int{$a=static::h();return $a->r>0?$a->r:$a->cr();}protected function ah(string $c,array $d,array $a):void{foreach(array_keys($d)as $b){if(!array_key_exists($b,$a)){throw new \InvalidArgumentException(sprintf('Configuration key "%s" for "%s" is not valid. Available keys: %s.',$b,$c,implode(', ',array_keys($a))));}}}protected function ca(string $a,array $b):void{if($b===[]){throw new \InvalidArgumentException(sprintf('No values declared for "%s". Provide at least one value.',$a));}foreach($b as $c){if(trim($c)===''){throw new \InvalidArgumentException(sprintf('Blank value declared for "%s". Every value must hold a non-space character.',$a));}}}protected function ds(string $a):void{try{sprintf($a,1,1);}catch(\ValueError|\ArgumentCountError $b){throw new \InvalidArgumentException(sprintf('Format "%s" for the "step_total" label is not valid (%s). Use a format that takes the step number and the total, such as "(%%d/%%d)".',$a,$b->getMessage()),0,$b);}}protected function du(string $a):void{if($a===''){return;}if(preg_match('/^ctrl-[a-z]$/',$a)!==1||in_array($a,static::RESERVED_CTRL_KEYS,TRUE)){throw new \InvalidArgumentException(sprintf('Back key "%s" for "back_key" is not valid. Use a Ctrl key from "ctrl-a" to "ctrl-z" other than "ctrl-c", "ctrl-h", "ctrl-i", "ctrl-j" and "ctrl-m", or "" to turn stepping back off.',$a));}}protected function bo(string $a):void{if(!in_array($a,static::NOTE_TYPES,TRUE)){throw new \InvalidArgumentException(sprintf('Note type "%s" is not valid. Use 1 of: %s.',$a,implode(', ',static::NOTE_TYPES)));}}protected function bi(int $a,string $b):void{if($a<0){throw new \InvalidArgumentException($this->c(sprintf('Scroll size %d for "%s" is not valid. Use 0 to show every option, or the number of options to show at once.',$a,$b)));}}protected function dt(mixed $a){if(is_callable($a)){return $a(...);}if(!is_resource($a)||get_resource_type($a)!=='stream'){throw new \InvalidArgumentException(sprintf('Output target of type "%s" for "output" is not valid. Provide a writable stream or a callable that receives each chunk.',get_debug_type($a)));}$b=stream_get_meta_data($a)['mode'];if(strpbrk($b,'waxc+')===FALSE){throw new \InvalidArgumentException(sprintf('Output stream for "output" is opened in read-only mode "%s". Provide a writable stream.',$b));}return $a;}protected function bj(string $a,array $b):void{if($b===[]){throw new \InvalidArgumentException($this->c(sprintf('No options declared for "%s". Provide at least one option.',$a)));}}protected function bk(string $d,string $e,mixed $a,array $b):string{$c=is_scalar($a)?trim((string)$a):get_debug_type($a);if(!array_key_exists($c,$b)){$f=$b===[]?'none':implode(', ',$this->an($b));throw new \InvalidArgumentException($this->c(sprintf('%s value "%s" for "%s" is not a valid option. Available options: %s.',$d,$c,$e,$f)));}return $c;}protected function ce(string $d,string $e,mixed $a,array $f):array{$g=is_array($a)?$a:[$a];$c=[];foreach($g as $b){if(is_scalar($b)&&trim((string)$b)===''){continue;}$c[]=$this->bk($d,$e,$b,$f);}return array_values(array_unique($c));}protected function dx(string|\Closure $a,string $b):void{if(is_string($a)&&!in_array($a,['options','default','selection'],TRUE)){throw new \InvalidArgumentException($this->c(sprintf('Order "%s" for "%s" is not valid. Use "options", "default" or "selection".',$a,$b)));}}protected function bl(string $e,array $a,string|\Closure $c,array $h,array $f):array{if($c instanceof \Closure){usort($a,function(string $i,string $j)use($e,$c):int{$d=$c($i,$j);if(!is_int($d)){$this->i();throw new \UnexpectedValueException($this->c(sprintf('Order for "%s" returned %s. An order closure compares 2 option keys and returns an int, as for usort().',$e,get_debug_type($d))));}return $d;});return $a;}$g=array_values(array_filter($this->an($h),fn(string $b):bool=>in_array($b,$a,TRUE)));return match($c){'selection'=>$a,'default'=>[...array_values(array_filter($f,fn(string $b):bool=>in_array($b,$a,TRUE))),...array_values(array_filter($g,fn(string $b):bool=>!in_array($b,$f,TRUE))),],default=>$g,};}protected function an(array $a):array{return array_map(strval(...),array_keys($a));}protected function av(string $a,array $b):string{return array_key_exists($a,$b)?$b[$a]:$a;}protected function bm(array $a,array $b):string{if($a===[]){return $this->d('none');}return implode(', ',array_map(fn(string $c):string=>$this->av($c,$b),$a));}protected function au(string $c,?int $a,int $b):int{$a??=$this->D;$this->bi($a,$c);return $a===0?$b:min($a,$b);}protected function ao(int $b,int $a,int $c):int{if($a<$b){return $a;}if($a>=$b+$c){return $a-$c+1;}return $b;}protected function cg(array|\Closure $b,string $a):array{$a=$this->c($a);if($b instanceof \Closure){$d=$b($a);return is_array($d)?array_values(array_map(fn(string|int|float|bool $h):string=>$this->c((string)$h),array_filter($d,is_scalar(...)))):[];}$e=array_values(array_map($this->c(...),$b));if($a===''){return $e;}$c=preg_match('//u',$a)===1?'/'.preg_quote($a,'/').'/iu':NULL;return array_values(array_filter($e,function(string $f)use($c,$a):bool{$g=$c===NULL?FALSE:preg_match($c,$f);return $g===FALSE?stripos($f,$a)!==FALSE:$g===1;}));}protected function dy(string $g,mixed $a,array $c,array $d):bool{if(is_bool($a)){return $a;}$e=is_scalar($a)?trim((string)$a):get_debug_type($a);$b=fn(string $h):string=>strtolower(trim($h));$f=$b($e);if(in_array($f,array_map($b,$c),TRUE)){return TRUE;}if(in_array($f,array_map($b,$d),TRUE)){return FALSE;}$i=implode(', ',array_merge($c,$d));throw new \InvalidArgumentException($this->c(sprintf('Discovered value "%s" for "%s" is not a valid answer. Accepted values: %s.',$e,$g,$i)));}protected function z(string $d,?callable $b,string $c):string{if($b===NULL){return $c;}$a=$this->bq($b,$c);if(!is_string($a)){$this->az($d,get_debug_type($a),'a string');}return $a;}protected function cf(string $c,?callable $d,array $e):array{if($d===NULL){return $e;}$a=$this->bq($d,$e);if(!is_array($a)||!array_is_list($a)){$this->az($c,get_debug_type($a),'a list of strings');}$f=[];foreach($a as $b){if(!is_string($b)){$this->az($c,'a list holding '.get_debug_type($b),'a list of strings');}$f[]=$b;}return $f;}protected function ch(string $d,?callable $b,bool $c):bool{if($b===NULL){return $c;}$a=$this->bq($b,$c);if(!is_bool($a)){$this->az($d,get_debug_type($a),'a boolean');}return $a;}protected function bq(callable $a,string|bool|array $b):mixed{try{return $a($b);}catch(\Throwable $c){$this->i();throw $c;}}protected function az(string $a,string $b,string $c):never{$this->i();throw new \UnexpectedValueException($this->c(sprintf('Transform for "%s" returned %s. A transform returns %s, the type the widget answers with.',$a,$b,$c)));}protected function ad(string $e,bool|string $c,?callable $f,string|bool|array $b,array $h):?string{$d=$this;$g=is_array($b)?$b===[]:is_string($b)&&trim($b)==='';if(($c===FALSE||!$g)&&$f===NULL){return NULL;}try{if($c!==FALSE&&$g){$a=is_string($c)&&trim($d->c($c))!==''?trim($c):$d->d('required');}else{$a=$f($b,$h);if($a!==NULL&&!is_string($a)){throw new \UnexpectedValueException($d->c(sprintf('Validator for "%s" returned %s. A validator returns NULL for a valid answer or an error message string.',$e,get_debug_type($a))));}$a=$a===NULL||trim($d->c($a))===''?NULL:trim($a);}if($a!==NULL&&static::$P instanceof \Closure){(static::$P)($e,$b,$a);}}catch(\Throwable $i){$d->i();throw $i;}return $a;}protected function aj(string $e,string $d,bool|string $f,?callable $g,string|bool|array $a,array $h,\Closure $i):void{$b=$this;$c=$b->ad($d,$f,$g,$a,$h);if($c===NULL){return;}$j=match(TRUE){is_bool($a)=>$a?'true':'false',is_array($a)=>implode(',',$a),default=>$a,};$k=$i($c);$b->e($k);$b->br(new \InvalidArgumentException($b->c(sprintf('%s value "%s" for "%s" is not valid. %s',$e,$j,$d,$c))));}protected function aa(bool $is_asking=TRUE):string{$b=$this;$c=array_key_last($b->p);if($is_asking&&$c!==NULL){$b->p[$c]['asked']=TRUE;}$d=$b->J??STDIN;$a=fread($d,1);if($a===FALSE||$a===''){return'eof';}return match(TRUE){$a==="\x03"=>'ctrl-c',$a==="\n",$a==="\r"=>'enter',$a==="\x7f",$a==="\x08"=>'backspace',$a==="\t"=>'tab',$a===' '=>'space',$a==="\x1b"=>$b->ef($d),ord($a)>=0x01&&ord($a)<=0x1A=>'ctrl-'.chr(ord($a)+0x60),default=>$a,};}protected function ef($c):string{$b=$this->bs($c);if($b!=='['&&$b!=='O'){return'escape';}$d='';do{$a=$this->bs($c);if($a===''){return'escape';}$d.=$a;}while($b==='['&&ord($a)>=0x20&&ord($a)<=0x3F);return match($d){'A'=>'up','B'=>'down','C'=>'right','D'=>'left','H','1~','7~'=>'home','F','4~','8~'=>'end','3~'=>'delete',default=>'unknown',};}protected function bs($a):string{$b=[$a];$c=NULL;$d=NULL;if(!stream_get_meta_data($a)['seekable']&&stream_select($b,$c,$d,0,static::ESCAPE_TIMEOUT)===0){return'';}return(string)fread($a,1);}protected function dz(string $b):void{if(strlen($b)!==1){return;}$a=ord($b);$c=match(TRUE){$a>=0xC2&&$a<=0xDF=>1,$a>=0xE0&&$a<=0xEF=>2,$a>=0xF0&&$a<=0xF4=>3,default=>0,};$d=$this->J??STDIN;while($c>0&&$this->bs($d)!==''){$c--;}}protected function ac(string $a):bool{return in_array($a,['ctrl-c','escape','eof'],TRUE);}protected function cd(string $a):bool{if($this->bn($a)!==NULL){return TRUE;}return in_array($a,['left','right','home','end','backspace','delete'],TRUE);}protected function bn(string $a):?string{return match(TRUE){$a==='space'=>' ',strlen($a)===1&&ord($a)>=32=>$a,default=>NULL,};}protected function cc(string $c,string $a,string $b,bool $g=FALSE):array{$d=$this->bn($c);if($d!==NULL){return $g?[$d,'']:[$a.$d,$b];}$e=$this->eg($a);$f=$this->cs($b);return match(TRUE){$c==='left'=>[substr($a,0,strlen($a)-strlen($e)),$e.$b],$c==='right'=>[$a.$f,substr($b,strlen($f))],$c==='home'=>['',$a.$b],$c==='end'=>[$a.$b,''],$c==='backspace'=>[substr($a,0,strlen($a)-strlen($e)),$b],$c==='delete'=>[$a,substr($b,strlen($f))],default=>[$a,$b],};}protected function ab(string $b):bool{$a=$this;if($a->s===''||$b!==$a->s||$a->m===NULL){return FALSE;}$a->z=$a->ct();return $a->z!==NULL;}protected function ct():?int{$b=$this->p;$d=array_pop($b);$e=$d['depth']??0;$c=NULL;for($a=count($b)-1;$a>=0;$a--){if(!$b[$a]['asked']){continue;}if($b[$a]['depth']<=$e){return $a;}$c??=$a;}return $c;}protected function eh(int $b):void{$a=$this;$c=$a->p[$b];$a->E=array_replace($a->E,array_filter($a->c,fn(mixed $d):bool=>$d!==NULL));$a->ax($a->y-$c['rows']);$a->p=array_slice($a->p,0,$b);$a->t=$c['key'];$a->z=NULL;}protected function cu():void{$a=$this;$a->y=0;$a->p=[];$a->E=[];$a->I=[];$a->t=NULL;$a->z=NULL;}protected function am(mixed $a):void{if($this->m!==NULL){$this->I[(string)$this->m['key']]=$a;}}protected function ai(array $ctx,mixed $a,\Closure $b):mixed{if(!array_key_exists('previous',$ctx)||!$b($ctx['previous'])){return $a;}return $ctx['previous'];}protected function dv():bool{return $this->J!==NULL||stream_isatty(STDIN);}protected function x():void{$a=$this;$a->l=$a->J===NULL?(shell_exec('stty -g 2>'.static::NULL_DEVICE)?:NULL):NULL;if($a->l!==NULL){$a->l=trim($a->l);$a->cl();$a->cj();}}protected function cl():void{shell_exec('stty -echo -icanon -isig -ixon -iexten min 1 time 0 2>'.static::NULL_DEVICE);}protected function i():void{$a=$this;if($a->l!==NULL){$a->ck($a->l);$a->cm();$a->l=NULL;}}protected function ck(string $a):void{shell_exec('stty '.$a.' 2>'.static::NULL_DEVICE);}protected function cm():void{$this->ba("\033[?25h");}protected function cj():void{$this->ba("\033[?25l");}protected function ea():bool{$a=$this;if(!$a->e||!$a->n){return FALSE;}if($a->S!==NULL){return $a->S;}if($a->h instanceof \Closure){return FALSE;}return stream_isatty($a->h??STDOUT);}protected function ci(string $d,string $e,string|callable $a,mixed $b):string{if(is_string($a)){return $a;}$c=$a($b);if(!is_string($c)){throw new \UnexpectedValueException($this->c(sprintf('The %s callable for task "%s" returned %s. It must return the text to draw.',$e,$d,get_debug_type($c))),0,$b instanceof \Throwable?$b:NULL);}return $c;}protected function ec(string $f,callable $p,\Closure $q,int $d,array $i,bool $c):mixed{$a=$this;$j=$a->h;$k=preg_split('//u',$a->a['spinner'],-1,PREG_SPLIT_NO_EMPTY)?:[$a->a['spinner']];$l=fn(int $r):array=>$a->bt($f,$a->b($k[$r%count($k)],'cyan'),$d,$i);$m=!$c&&!$a->ay();$g=match(TRUE){$c=>$a->e($l(0)),$m=>0,default=>$a->e($a->j($f,'active','cyan',$d,$i)),};$n=$c?$a->ei($l,$g):NULL;$h=NULL;$e=NULL;try{try{$h=$p();}catch(\Throwable $e){}$b=$q($h,$e);}catch(\Throwable $s){$a->cv($n);if($c){$a->af($j,fn()=>$a->ax($g));}throw $s;}$a->cv($n);$t=$a->cw($b['ok'],$b['hint'],$b['details'],$b['message'],'',$d,$b['open']);$u=$c||$m?$a->cx($f,$b['ok'],$d,$b['open']):[];$o=[...$u,...$t];$a->af($j,fn():int=>$c?$a->g($g,$o):$a->e($o));if($e instanceof \Throwable){$a->br($e);}return $h;}protected function eb(string $d,callable $r,\Closure $s,int $b,array $c,bool $e):mixed{$a=$this;$i=$a->h;$f=$a->e($a->j($d,'active','cyan',$b,$c));$j=count($a->g);$t=$e?function()use($j,$d,$b,$c,&$f):void{$f=$this->g($f,array_merge($this->j($d,'active','cyan',$b,$c),$this->ej($this->g[$j],$b,$c)));}:function(string $u)use($b,$c):void{$this->e($this->bu($u,$b,$c));};$a->g[]=['lines'=>[],'partial'=>'','is_live'=>$e,'draw'=>$t,'output'=>$i];$v=ob_get_level();ob_start(fn(string $w):string=>$a->ek($j,$w),1);$g=[];$n=NULL;$k=NULL;try{try{$n=$r();}catch(\Throwable $k){}finally{$g=$a->el($j,$v);}$h=$s($n,$k);}catch(\Throwable $x){if($e){$y=array_merge($a->j($d,'active','red',$b,$c),$a->cy($g,$b,$c));$a->af($i,fn():int=>$a->g($f,$y));}throw $x;}$l=$h['ok'];$m=$h['open'];$q=$g!==[]?[$a->a().($b>0?$a->f($b,$m):'')]:[];$o=count($g);$z=$e&&$l&&$o>0?sprintf(' (%d %s)',$o,$a->d($o===1?'line':'lines')):'';$p=$a->cw($l,$h['hint'],$h['details'],$h['message'],$z,$b,$m);if($e){$A=$l?$p:array_merge($a->cy($g,$b,$m),$q,$p);$B=array_merge($a->cx($d,$l,$b,$m),$A);$a->af($i,fn():int=>$a->g($f,$B));}else{$a->af($i,fn():int=>$a->e(array_merge($q,$p)));}if($k instanceof \Throwable){$a->br($k);}return $n;}protected function ek(int $b,string $c):string{$a=$this;$a->H='';$a->bv($b,$c);$d=$a->H??'';$a->H=NULL;return $d;}protected function bv(int $b,string $f):void{$a=$this;if(!isset($a->g[$b])||$f===''){return;}$i=$a->K;$a->K=$b;$c=$a->g[$b];$g=explode("\n",$c['partial'].$f);$e=array_pop($g);$h=strrpos(rtrim($e,"\r"),"\r");$a->g[$b]['partial']=$h===FALSE?$e:substr($e,$h+1);try{foreach($g as $d){$d=$a->cz($d);$a->g[$b]['lines'][]=$d;if(!$c['is_live']){($c['draw'])($d);}}if($c['is_live']){($c['draw'])();}}finally{$a->K=$i;}}protected function el(int $b,int $c):array{$a=$this;try{while(ob_get_level()>$c+1){ob_end_flush();}if(ob_get_level()===$c+1){ob_end_flush();}if($a->g[$b]['partial']!==''){$a->bv($b,"\n");}return $a->g[$b]['lines'];}finally{$a->g=array_slice($a->g,0,$b);while(ob_get_level()>$c){ob_end_clean();}}}protected function cz(string $a):string{$a=rtrim($a,"\r");$b=strrpos($a,"\r");return $b===FALSE?$a:substr($a,$b+1);}protected function ei(\Closure $b,int $c):?int{if(!function_exists('pcntl_fork')||!function_exists('posix_kill')||$this->h instanceof \Closure||($this->h===NULL&&ob_get_level()>0)){return NULL;}$d=getmypid();$a=pcntl_fork();if($a!==0){return $a>0?$a:NULL;}$e=$this->h??STDOUT;$f=0;while(posix_getppid()===$d){usleep(static::SPINNER_INTERVAL);fwrite($e,"\033[{$c}A\r".implode(PHP_EOL,$b(++$f)).PHP_EOL);}posix_kill((int)getmypid(),SIGKILL);return NULL;}protected function cv(?int $a):void{if($a===NULL){return;}posix_kill($a,SIGKILL);pcntl_waitpid($a,$b);}protected function ba(string $c):void{$a=$this;$b=match(TRUE){$a->g!==[]=>$a->g[0]['output'],$a->G!==[]=>$a->G[array_key_last($a->G)],default=>$a->h,};if($a->H!==NULL&&$b===NULL){$a->H.=$c;return;}$d=$a->da();if($d!==NULL&&$b!==NULL){$a->bv($d,$c);return;}if($b instanceof \Closure){$b($c);return;}if($b!==NULL){fwrite($b,$c);return;}echo $c;}protected function af($a,\Closure $b):void{$this->G[]=$a;try{$b();}finally{array_pop($this->G);}}protected function br(\Throwable $a):never{$this->N[$a]=TRUE;throw $a;}protected function e(array $c):int{$a=$this;if($a->t!==NULL){return 0;}$a->ba(implode(PHP_EOL,$c).PHP_EOL);$d=$a->ag();$b=0;foreach($c as $e){$b+=max(1,(int)ceil($a->l($e)/$d));}$a->Q=NULL;if(!$a->ay()){$a->y+=$b;}return $b;}protected function ay():bool{return $this->da()!==NULL;}protected function da():?int{$a=($this->K??count($this->g))-1;return $a>=0?$a:NULL;}protected function g(int $a,array $b):int{$this->ax($a);return $this->e($b);}protected function ax(int $a):void{if($a<=0){return;}$this->ba("\033[{$a}A\r\033[J");if(!$this->ay()){$this->y-=$a;}}protected function b(string $a,string $b):string{return isset($this->d[$b])?$this->d[$b].$a.$this->d['reset']:$a;}protected function u(string $d,string $e):string{$a=$this;$f=preg_split('/(\033\[[0-9;:]*m)/',$d,-1,PREG_SPLIT_DELIM_CAPTURE)?:[$d];$b='';foreach($f as $g=>$c){if($g%2===0){$b.=$a->c($c);continue;}if(!$a->n){continue;}$b.=$c;if($a->cq($c)){$b.=$a->d[$e]??'';}}return $a->b($b,$e);}protected function cq(string $c):bool{$b=explode(';',substr($c,2,-1));$d=count($b);for($a=0;$a<$d;$a++){if(in_array($b[$a],['38','48','58'],TRUE)){$a+=match($b[$a+1]??''){'5'=>2,'2'=>4,default=>0,};continue;}if(preg_match('/^(?:0*|2[0-9]|39|49)$/',$b[$a])===1){return TRUE;}}return FALSE;}protected function c(string $a):string{$a=preg_replace(static::ESCAPE_PATTERN,'',$a)??$a;$a=preg_replace('/[\t\n\x0b\x0c\r]+/',' ',$a)??$a;$a=preg_replace('/[\x00-\x1f\x7f]/','',$a)??$a;if(preg_match('/\xC2[\x80-\x9F]/',$a)===1){$d=$a;$b=0;for($c=0,$f=strlen($a);$c<$f;$c++){$e=ord($a[$c]);if($b>0&&$e>=0x80&&$e<=0x9F&&$d[$b-1]==="\xC2"){$b--;continue;}$d[$b++]=$a[$c];}$a=substr($d,0,$b);}if(preg_match('//u',$a)!==1){$a=preg_replace(static::LONE_C1_PATTERN,'$1',$a)??$a;}return $a;}protected function bp(string $a):string{return preg_replace(static::ESCAPE_PATTERN,'',$a)??$a;}protected function ag():int{$a=$this;if($a->r>0){return $a->r;}return $a->Q??=$a->cr();}protected function cr():int{$a=$this;if($a->M===NULL||microtime(TRUE)-$a->R>=static::COLUMNS_REFRESH){$a->M=$a->em();$a->R=microtime(TRUE);}return $a->M;}protected function em():int{$a=trim((string)getenv('COLUMNS'));if(preg_match('/^[1-9]\d*$/',$a)===1){return(int)$a;}if(PHP_OS_FAMILY==='Windows'||!stream_isatty(STDIN)){return static::DEFAULT_COLUMNS;}$b=trim((string)shell_exec('stty size 2>'.static::NULL_DEVICE));return preg_match('/^\d+ ([1-9]\d*)$/',$b,$c)===1?(int)$c[1]:static::DEFAULT_COLUMNS;}protected function l(string $a):int{return array_sum(array_map($this->db(...),$this->bw($this->bp($a))));}protected function bw(string $d):array{if(preg_match_all('/./su',$d,$e)===FALSE){return str_split($d);}$a=[];foreach($e[0]as $b){$c=array_key_last($a);if($c!==NULL&&$this->dc($a[$c],$b)){$a[$c].=$b;continue;}$a[]=$b;}return $a;}protected function cs(string $a):string{return $this->bw($a)[0]??'';}protected function eg(string $b):string{$a=$this->bw($b);return $a===[]?'':$a[count($a)-1];}protected function dc(string $a,string $b):bool{if(str_ends_with($a,"\u{200D}")||preg_match('/^[\p{Mn}\p{Me}\x{200D}\x{FE00}-\x{FE0F}\x{1F3FB}-\x{1F3FF}]$/u',$b)===1){return TRUE;}return preg_match('/^[\x{1F1E6}-\x{1F1FF}]$/u',$a)===1&&preg_match('/^[\x{1F1E6}-\x{1F1FF}]$/u',$b)===1;}protected function db(string $a):int{if(preg_match(static::WIDE_PATTERN,$a)===1){return 2;}return preg_match('/^[\p{Mn}\p{Me}\p{Cf}]+$/u',$a)===1?0:1;}protected function k(string $b,string $e,string $c):array{$a=$this;$d=$a->ag();return $a->ap($b,$e,$c,$d-$a->l($b),$d-$a->l($c));}protected function v(string $e,string $c,string $d):array{$b=$this;$a=str_repeat(' ',strspn($b->bp($c),' '));$f=preg_match(static::WIDE_PATTERN,$c)===1?2:1;$a=$b->ag()-$b->l($d.$a)>=$f?$a:'';return $b->k($e,$c,$d.$a);}protected function ap(string $h,string $e,string $m,int $f,int $i):array{$a=$this;if($f<1||$i<1||$a->l($e)<=$f){return[$h.$e];}$j=$a->en($e);$n=$a->eo($j,$f,$i);$g=[];$b=$h;$k=0;$d='';$o=0;foreach($j as $p){foreach($p['units']as $c){$l=$n[$o++];if($l===NULL){continue;}while($l>$k){$g[]=$d!==''?$b.$a->d['reset']:$b;$b=$m.$d;$k++;}$b.=$c['text'];if($c['kind']==='style'){$d=$c['text']===$a->d['reset']||preg_match('/^\033\[0*m$/',$c['text'])===1?'':$d.$c['text'];}}}$g[]=$b;return $g;}protected function en(string $h):array{if(preg_match_all('/\033\[[0-9;:]*m| |./su',$h,$i)===FALSE){preg_match_all('/\033\[[0-9;:]*m| |./s',$h,$i);}$e=[];foreach($i[0]as $a){$f=match(TRUE){preg_match('/^\033\[[0-9;:]*m$/',$a)===1=>'style',$a===' '=>'space',default=>'char',};$g=end($e);if($f==='char'&&$g!==FALSE&&$g['kind']==='char'&&$this->dc($g['text'],$a)){$a=$g['text'].$a;array_pop($e);}$j=$f==='char'?$this->db($a):(int)($f==='space');$e[]=['text'=>$a,'kind'=>$f,'width'=>$j];}$b=[];foreach($e as $c){$d=array_key_last($b);if($d===NULL||($c['kind']!=='style'&&$b[$d]['space']!==($c['kind']==='space'))){$b[]=['space'=>$c['kind']==='space','width'=>0,'units'=>[]];$d=array_key_last($b);}$b[$d]['units'][]=$c;$b[$d]['width']+=$c['width'];}return $b;}protected function eo(array $i,int $k,int $j):array{$f=[];$c=0;$a=0;$d=$k;$g=FALSE;foreach($i as $l=>$b){if($b['space']&&($c>0||$a>0)){$h=$a+$b['width']+($i[$l+1]['width']??0)<=$d;foreach($b['units']as $e){$f[]=$h||$e['kind']==='style'?$c:NULL;}$a+=$h?$b['width']:0;$g=!$h;continue;}if($g||$a+$b['width']>$d){if($a>0){$c++;$a=0;$d=$j;}$g=FALSE;}foreach($b['units']as $e){if($a>0&&$a+$e['width']>$d){$c++;$a=0;$d=$j;}$f[]=$c;$a+=$e['width'];}}return $f;}protected function ep(string $b,string $f):string{$a=$this;$d=$a->ag();$g=$a->k($b,$f,$b);if(count($g)===1&&$a->l($g[0])<=$d){return $g[0];}$i=$a->b($a->a['ellipsis'],'dim');$e=$d-$a->l($i);if($e<1){$c=$a->ap('',$b.$f,'',$d,$d)[0];return $a->l($c)<=$d?$c:'';}$h=$e-$a->l($b);$c=$h>0?$a->ap($b,$f,$b,$h,$h)[0]:$a->ap('',$b.$f,'',$e,$e)[0];if($a->l($c)>$e){$c='';}return $c.$i;}protected function t(string $a):string{return str_repeat(' ',$this->l($a));}protected function d(string $a):string{return $this->c($this->w[$a]??'');}protected function a():string{return $this->b($this->a['bar'],'gray');}protected function r(bool $a):string{return($a?$this->b($this->a['pointer'],'cyan'):' ').' ';}protected function dd(int $c,array $d):string{$b='  ';for($a=1;$a<$c;$a++){$b.=($d[$a]??FALSE)?$this->b($this->a['bar'],'gray').'  ':'   ';}return $b;}protected function f(int $c,array $d):string{$b='  ';for($a=1;$a<=$c;$a++){$b.=($d[$a]??FALSE)?$this->b($this->a['bar'],'gray').'  ':'   ';}return $b;}protected function w(string $a,array $ctx):string{$a=$this->c($a);if(!isset($ctx['number'])){return $a;}$b=$ctx['number'];$c=is_int($ctx['total']??NULL)?sprintf($this->d('step_total'),(int)$b,$ctx['total']):'('.$b.')';return $a.' '.$this->b($c,'dim');}protected function co(string $b):array{$a=$this;$b=$a->c($b);$c=$a->b($a->a['intro'],'gray').$a->b['indent'];return['',...$a->k($c,$a->b($b,'bold'),$a->a().$a->b['indent']),$a->a(),];}protected function cp(string $b,bool $d=TRUE,string $e='green'):array{$a=$this;$b=$a->c($b);$c=$a->b($a->a['outro'],'gray').$a->b['indent'];return[...($d?[$a->a()]:[]),...$a->k($c,$a->b($b,$e),$a->t($c)),'',];}protected function eq(string $g,string $e,bool $f):array{$a=$this;$b=$f?['']:[];$h=$a->b($a->a[$f?'intro':'section'],'gray');$c=$a->a().$a->b['indent'];foreach(explode("\n",$g)as $i=>$d){$b=array_merge($b,$a->k(($i===0?$h:$a->a()).$a->b['indent'],$a->b($a->c($d),'bold'),$c));}if($e!==''){foreach(explode("\n",$e)as $d){$b=array_merge($b,$a->v($c,$a->b($a->c($d),'dim'),$c));}}$b[]=$a->a();return $b;}protected function cn(string $h,string $i,int $b=0,array $e=[]):array{$a=$this;$c='note_'.$i;$f=$a->a().($b>0?$a->f($b,$e):$a->b['indent']);$g=explode("\n",$h);$d=$a->bt($a->u(array_shift($g),$c),$a->b($a->a[$c],$c),$b,$e);foreach($g as $j){$d=array_merge($d,$a->v($f,$a->u($j,$c),$f));}$d[]=$a->a().($b>0?$a->f($b,$e):'');return $d;}protected function j(string $a,string $b,string $c,int $d=0,array $e=[]):array{return $this->bt($a,$this->b($this->a[$b],$c),$d,$e);}protected function bt(string $d,string $e,int $b=0,array $c=[]):array{$a=$this;$f=($b>0?$a->a().$a->dd($b,$c):'').$e.$a->b['indent'];return $a->v($f,$d,$a->a().($b>0?$a->f($b,$c):$a->b['indent']));}protected function o(string $f,int $b=0,array $d=[]):array{$a=$this;$e=$a->a().($b>0?$a->f($b,$d):$a->b['indent']);$c=[];foreach(explode("\n",$f)as $g){$c=array_merge($c,$a->v($e,$a->u($g,'dim_italic'),$e));}$c[]=$a->a().($b>0?$a->f($b,$d):'');return $c;}protected function aw(string $g,int $c=0,array $h=[]):array{$a=$this;$d=$a->a().($c>0?$a->f($c,$h):'');$e=$d.$a->b['hint_cont'];$f=$d.$a->b['hint_indent'].$a->b($a->a['hint_arrow'],'dim').' ';$b=[];foreach(explode("\n",$g)as $i){$b=array_merge($b,$a->v($f,$a->b($a->c($i),'dim_italic'),$e));$f=$e;}return $b;}protected function n(string $e,int $b=0,array $f=[]):array{$a=$this;if($e===''){return[];}$c=$b>0?$a->f($b,$f):$a->b['indent'];$d=[$a->a().($b>0?$c:'')];foreach(explode("\n",$e)as $g){$d=array_merge($d,$a->v($a->a().$c,$a->b($a->c($g),'dim'),$a->a().$c));}return $d;}protected function q(string $e,int $f=0,array $g=[]):array{$a=$this;if(!$a->F){return[];}$d=$a->d('legend_move')===''?'':$a->a['legend_vertical'].' '.$a->d('legend_move');$h=$a->d('legend_toggle')===''?'':$a->a['legend_horizontal'].' '.$a->d('legend_toggle');$b=$a->d('legend_enter');$c=match($e){'select'=>[$d,$b],'multiselect'=>[$d,$a->d('legend_space'),$b],'suggest'=>[$a->d('legend_type'),$d,$b],'confirm'=>[$h,$a->d('legend_yes_no'),$b],'pause'=>[$a->d('legend_any_key')],'pause_enter'=>[$a->d('legend_continue')],default=>[$b],};if($a->s!==''&&$a->d('legend_back')!==''&&$a->m!==NULL&&$a->ct()!==NULL){$c[]=str_replace('-','+',$a->s).' '.$a->d('legend_back');}$c=array_filter($c,fn(string $i):bool=>trim($i)!=='');return $a->n(implode(' '.$a->a['legend_separator'].' ',$c),$f,$g);}protected function p(?string $b,int $c=0,array $f=[]):array{$a=$this;if($b===NULL){return[];}$d=$a->a().($c>0?$a->f($c,$f):$a->b['indent']);$e=$a->a['error'].' ';return $a->k($d,$a->b($e.$a->c($b),'red'),$d.$a->t($e));}protected function ae(array $b,int $c,int $d,int $e,int $f=0,array $j=[]):array{$a=$this;if($d>=$e){return $b;}$g=$a->a().($f>0?$a->f($f,$j):'');$h=fn(string $k,int $i):string=>$i>0?$g.$a->r(FALSE).$a->b($a->a[$k].' '.$i.' '.$a->d('more'),'dim'):$g;return[$h('scroll_up',$c),...$b,$h('scroll_down',$e-$c-$d),];}protected function cb(string $b,string $c,bool $h,string $i):string{$a=$this;$d=$a->b('█','cyan');if($b===''&&$c===''){return $a->b($i,'gray').$d;}$f=$h?'input_default':'white';$b=$a->b($a->c($b),$f);$c=$a->c($c);if($c===''){return $b.$d;}$e=$a->cs($c);$g=$a->b(substr($c,strlen($e)),$f);if($a->d['input_cursor']===''){return $b.$d.$e.$g;}return $b.$a->b($e,'input_cursor').$g;}protected function s(string $c,string $d,int $b=0,array $e=[]):array{$a=$this;$c=$a->c($c);$d=$a->c($d);$f=$a->a().($b>0?$a->f($b,$e):$a->b['indent']);return[...$a->j($c,'completed','cyan',$b,$e),...$a->k($f,$a->b($d,'dim'),$f),$a->a().($b>0?$a->f($b,$e):''),];}protected function al(string $d,string $c,int $b=0,array $e=[]):array{$a=$this;$d=$a->c($d);$c=$a->c($c);$f=$a->a().($b>0?$a->f($b,$e):$a->b['indent']);$g=$a->b($a->d('cancelled'),'red');return[...$a->j($d,'active','red',$b,$e),...$a->k($f,$c===''?$g:$a->b($c,'dim').' '.$g,$f),$a->a().($b>0?$a->f($b,$e):''),];}protected function ak(string $e,string $c,string $g,int $b=0,array $d=[]):array{$a=$this;$e=$a->c($e);$c=$a->c($c);$f=$a->a().($b>0?$a->f($b,$d):$a->b['indent']);return[...$a->j($e,'active','red',$b,$d),...($c===''?[]:$a->k($f,$a->b($c,'dim'),$f)),...$a->p($g,$b,$d),$a->a().($b>0?$a->f($b,$d):''),];}protected function cx(string $a,bool $d,int $b=0,array $c=[]):array{return $d?$this->j($a,'completed','cyan',$b,$c):$this->j($a,'active','red',$b,$c);}protected function cw(bool $f,string $g,array $j,string $k,string $h='',int $c=0,array $e=[]):array{$a=$this;$d=$a->a().($c>0?$a->f($c,$e):$a->b['indent']);$b=[];if($g!==''){foreach(explode("\n",$g)as $l){$b=array_merge($b,$a->v($d,$a->u($l,'dim'),$d));}}foreach($j as $m){$b=array_merge($b,$a->bu($m,$c,$e));}$i=$a->a[$f?'success':'error'].' ';$n=$a->b($i.$a->c($k),$f?'green':'red').($h!==''?$a->b($h,'dim'):'');$b=array_merge($b,$a->k($d,$n,$d.$a->t($i)));$b[]=$a->a().($c>0?$a->f($c,$e):'');return $b;}protected function cy(array $b,int $c=0,array $d=[]):array{$a=[];foreach($b as $e){$a=array_merge($a,$this->bu($e,$c,$d));}return $a;}protected function ej(array $b,int $e=0,array $h=[]):array{$a=$this;$c=$b['lines'];if($b['partial']!==''){$c[]=$a->cz($b['partial']);}$d=max(0,count($c)-static::STREAM_WINDOW);$f=$a->a().($e>0?$a->f($e,$h):$a->b['indent']);$g=$d>0?[$f.$a->b($a->a['scroll_up'].' '.$d.' '.$a->d('more'),'dim')]:[];foreach(array_slice($c,$d)as $i){$g[]=$a->ep($f.$a->b['indent'],$a->u($i,'dim'));}return $g;}protected function bu(string $d,int $b=0,array $e=[]):array{$a=$this;$c=$a->a().($b>0?$a->f($b,$e):$a->b['indent']).$a->b['indent'];return $a->v($c,$a->u($d,'dim'),$c);}protected function ed(array $k,array $f):array{$a=$this;if($k===[]&&$f===[]){return[];}$g=[];if($f!==[]){$g[]=['cells'=>$a->de($f,'headers'),'text'=>'','base'=>'bold'];}foreach(array_values($k)as $i=>$j){$g[]=is_string($j)?['cells'=>NULL,'text'=>$j,'base'=>'bold']:['cells'=>$a->de($j,sprintf('row %d',$i)),'text'=>'','base'=>''];}$c=$a->er($g);$l=[array_sum($c)+3*(count($c)-1)];$b=[];$d=NULL;foreach($g as $i=>$e){$h=$e['cells']!==NULL;if($d===NULL){$b[]=$a->aq($c,FALSE,$h,'top');}elseif(!$h||$d['cells']===NULL||($i===1&&$f!==[])){$b[]=$a->aq($c,$d['cells']!==NULL,$h,'middle');}$b=$h?array_merge($b,$a->bb($e['cells'],$c,$e['base'])):array_merge($b,$a->bb([$e['text']],$l,$e['base']));$d=$e;}$b[]=$a->aq($c,$d!==NULL&&$d['cells']!==NULL,FALSE,'bottom');$b[]=$a->a();return $b;}protected function de(mixed $b,string $c):array{if(!is_array($b)){throw new \InvalidArgumentException(sprintf('Table %s of type "%s" is not valid. Provide a list of cells, or a string for a section row.',$c,get_debug_type($b)));}$d=[];foreach($b as $a){if(!is_string($a)&&!is_int($a)&&!is_float($a)){throw new \InvalidArgumentException(sprintf('Table %s holds a cell of type "%s". A cell must be a string, an integer or a float.',$c,get_debug_type($a)));}$d[]=(string)$a;}return $d;}protected function er(array $f):array{$c=$this;$d=max(1,...array_map(fn(array $b):int=>count($b['cells']??[]),$f));$a=array_fill(0,$d,0);$e=0;foreach($f as $b){if($b['cells']===NULL){$e=max($e,$c->bc($b['text'],$b['base']));continue;}foreach($b['cells']as $g=>$h){$a[$g]=max($a[$g],$c->bc($h,$b['base']));}}$a[$d-1]+=max(0,$e-(array_sum($a)+3*($d-1)));$i=$c->ag()-$c->l($c->bd())-3*$d-1;while(array_sum($a)>$i&&max($a)>1){$j=array_keys($a,max($a),TRUE);$a[(int)end($j)]--;}return array_values($a);}protected function ee(string $e,string $c):array{$a=$this;$f=$a->ag()-$a->l($a->bd())-4;$b=max(1,min($f,max($a->bc($e,''),$a->bc($c,'bold'))));$d=[$a->aq([$b],FALSE,FALSE,'top')];if($c!==''){$g=$a->df($c,'bold',$b);$h=max(0,...array_map($a->l(...),$g));$d=array_merge($d,$a->bb([$c],[$b],'bold'));$d[]=$a->dg([$a->b(str_repeat($a->a['box_horizontal'],$h),'gray')],[$b]);}return[...$d,...$a->bb([$e],[$b],''),$a->aq([$b],FALSE,FALSE,'bottom'),$a->a(),];}protected function bd():string{return $this->a().$this->b['indent'];}protected function aq(array $d,bool $b,bool $c,string $e):string{$a=$this;$f=match(TRUE){$b&&$c=>'box_cross',$b=>'box_bottom_tee',$c=>'box_top_tee',default=>'box_horizontal',};[$g,$h]=match($e){'top'=>['box_top_left','box_top_right'],'bottom'=>['box_bottom_left','box_bottom_right'],default=>['box_left_tee','box_right_tee'],};$i=array_map(fn(int $j):string=>str_repeat($a->a['box_horizontal'],$j+2),$d);return $a->bd().$a->b($a->a[$g].implode($a->a[$f],$i).$a->a[$h],'gray');}protected function bb(array $e,array $c,string $f):array{$a=[];foreach($c as $g=>$h){$a[]=$this->df($e[$g]??'',$f,$h);}$i=max(1,...array_map(count(...),$a));$d=[];for($b=0;$b<$i;$b++){$d[]=$this->dg(array_map(fn(array $j):string=>$j[$b]??'',$a),$c);}return $d;}protected function dg(array $e,array $f):string{$a=$this;$b=$a->b($a->a['box_vertical'],'gray');$c=$a->bd().$b;foreach($f as $g=>$h){$d=$e[$g]??'';$c.=' '.$d.str_repeat(' ',max(0,$h-$a->l($d))).' '.$b;}return $c;}protected function df(string $g,string $h,int $b):array{$d=[];foreach(explode("\n",$g)as $e){$a=str_repeat(' ',strspn($e,' '));$a=strlen($a)<$b?$a:'';foreach($this->ap('',$this->u($e,$h),$a,$b,$b-strlen($a))as $c){preg_match_all('/\033\[[0-9;:]*m/',$c,$i);$f=end($i[0]);$d[]=$f!==FALSE&&preg_match('/^\033\[0*m$/',$f)!==1?$c.$this->d['reset']:$c;}}return $d;}protected function bc(string $a,string $b):int{return max(array_map(fn(string $c):int=>$this->l($this->u($c,$b)),explode("\n",$a)));}protected static function dw(array $e,array $c):?array{['intro'=>$f,'outro'=>$x,'cancelled'=>$y,'failed'=>$z,'numbering'=>$b,'symbols_unicode'=>$g,'symbols_ascii'=>$h,'colors'=>$i,'spacing'=>$j,'labels'=>$k,'unicode'=>$l,'ansi'=>$m,'env_prefix'=>$n,'truthy'=>$o,'falsy'=>$p,'output'=>$q,'interactive'=>$r,'scroll'=>$s,'width'=>$t,'legend'=>$u,'back_key'=>$v,]=$c;$a=static::h();$d=NULL;if(is_string($b)&&$b!=='total'){throw new \InvalidArgumentException(sprintf('Numbering "%s" for "numbering" is not valid. Use TRUE to number steps, "total" to number them with the total, or FALSE for no numbers.',$b));}if($g!==NULL||$h!==NULL||$i!==NULL||$j!==NULL||$k!==NULL||$l!==NULL||$m!==NULL||$n!==NULL||$o!==NULL||$p!==NULL||$q!==NULL||$r!==NULL||$s!==NULL||$t!==NULL||$u!==NULL||$v!==NULL){$d=$a->dq();static::configure($g,$h,$i,$j,$k,$l,$m,$n,$o,$p,$q,$r,$s,$t,$u,$v);}$a->c=[];$a->cu();static::$k=TRUE;try{$a->dh($e);$c=['numbering'=>$b,];if($a->e){$a->x();}if($a->l!==NULL){register_shutdown_function(function()use($a):void{$a->i();});}$a->be('intro',$f);try{do{$a->c=[];$a->o=[];$a->i=$f!==NULL;$w=$a->di($e,0,$c,'');}while($w==='back');}catch(\Throwable $A){if($a->i||$a->y>0){$a->i=TRUE;$a->be('failed',$z??$a->d('failed'));}throw $A;}if($w==='cancelled'){$a->be('cancelled',$y);return NULL;}$a->be('outro',$x);return $a->c;}finally{$a->i();$a->m=NULL;$a->i=FALSE;$a->cu();static::$k=FALSE;if($d!==NULL){$a->dr($d);}}}protected function be(string $d,string|callable|null $a):void{$b=$this;if($a!==NULL&&!is_string($a)){$c=$a($b->c);if($c!==NULL&&!is_string($c)){throw new \UnexpectedValueException(sprintf('The %s callable of a flow returned %s. It must return the text to draw, or NULL when it draws its own.',$d,get_debug_type($c)));}$a=$c;}if($a===NULL){return;}$b->e($d==='intro'?$b->co($a):$b->cp($a,!$b->i,$d==='failed'?'red':'green'));}protected function dh(array $e):void{$b=$this;foreach($e as $a){if($b->ar($a)){continue;}if($b->bf($a)){if(is_string($a['__type'])){$b->bo($a['__type']);}continue;}$c=$a['__key'];$d=$b->A.strtoupper($c);if(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/',$d)!==1){throw new \InvalidArgumentException(sprintf('Step "%s" is looked up as the environment variable "%s", which cannot be exported. A variable name may hold only letters, digits and underscores, and may not start with a digit.',$c,$d));}$f=$a['__children'];$b->dh($f);}}protected function at(array $b):?callable{$a=$b['__condition']??NULL;return is_callable($a)?$a:NULL;}protected function ar(array $a):bool{return array_key_exists('__section',$a);}protected function bf(array $a):bool{return array_key_exists('__note',$a);}protected function dj(array $a):bool{return($a['__numbered']??TRUE)!==FALSE;}protected function bg(array $b,array $c):bool{foreach($b as $d){$a=$this->at($d);if($a===NULL||$a($c)){return TRUE;}}return FALSE;}protected function es(array $e):int{$a=$this;$c=0;foreach($e as $b){if($a->ar($b)||$a->bf($b)||!$a->dj($b)){continue;}$d=$a->at($b);if($d===NULL||$a->et($d)){$c++;}}return $c;}protected function et(callable $a):bool{set_error_handler(static function(int $b,string $c):never{throw new \ErrorException($c,0,$b);});try{return(bool)$a($this->c);}catch(\Throwable){return FALSE;}finally{restore_error_handler();}}protected function bx(int $a,bool $b):void{if($a<1){return;}if($b){unset($this->o[$a]);return;}$this->o[$a]=TRUE;}protected function m(mixed $d,array $e):array{$a=$this;$b=$a->m;if($b===NULL){return $e;}$c=$a->c;$c[(string)$b['key']]=$d;$a->bx($b['depth'],!$a->bg($b['rest'],$c));return $a->o;}protected function eu(array $b,array $f):void{$a=$this;$c=$a->at($b);if($c!==NULL&&!$c($a->c)){return;}$d=[];foreach($f as $e){if($a->ar($e)){break;}$d[]=$e;}if(!$a->bg($d,$a->c)){return;}$g=$b['__section'];$h=$b['__description']??'';$a->e($a->eq($g,$h,!$a->i));$a->i=TRUE;}protected function ev(array $b,array $f,int $c):void{$a=$this;$d=$a->at($b);if($d!==NULL&&!$d($a->c)){return;}$a->bx($c,!$a->bg($f,$a->c));if($a->t!==NULL){$a->i=TRUE;return;}$g=$a->dk('message',$b['__note'],'the text to draw');$e=$a->dk('type',$b['__type'],sprintf('1 of: %s',implode(', ',static::NOTE_TYPES)));$a->bo($e);$a->e($a->cn($g,$e,$c,$a->o));$a->i=TRUE;}protected function dk(string $c,mixed $a,string $d):string{if(!$a instanceof \Closure){return $a;}$b=$a($this->c);if(!is_string($b)){throw new \UnexpectedValueException(sprintf('The %s closure of a note returned %s. It must return %s.',$c,get_debug_type($b),$d));}return $b;}protected function by(array $c):void{$b=$this;foreach($c as $a){if($b->ar($a)||$b->bf($a)){continue;}$d=$a['__key'];$b->c[$d]=NULL;$e=$a['__children'];$b->by($e);}}protected function di(array $e,int $d,array $f,string $m):string{$a=$this;$g=0;$h=0;foreach($e as $b){$h++;if($a->ar($b)){$a->eu($b,array_slice($e,$h));continue;}if($a->bf($b)){$a->ev($b,array_slice($e,$h),$d);continue;}$c=$b['__key'];$t=$b['__call'];$k=$b['__children'];$n=$a->at($b);if($n!==NULL&&!$n($a->c)){$a->by([$b]);continue;}$i=($f['numbering']??FALSE)&&$a->dj($b);if($i){$g++;}$j=array_slice($e,$h);$a->bx($d,$j===[]);$a->m=['key'=>$c,'depth'=>$d,'rest'=>$j];$o=$m!==''?$m.'.'.$g:(string)$g;$u=$i&&$d===0&&$f['numbering']==='total'?$g+$a->es($j):NULL;$p=getenv($a->A.strtoupper($c));$ctx=['depth'=>$d,'is_last'=>$j===[],'open'=>$a->o,'results'=>$a->c,'number'=>$i?$o:NULL,'total'=>$u,'discovered'=>$p!==FALSE?$p:NULL,'truthy'=>$a->B,'falsy'=>$a->C,];if(array_key_exists($c,$a->I)){$ctx['previous']=$a->I[$c];}$q=$a->t!==NULL&&$a->t!==$c&&array_key_exists($c,$a->E);if(!$q){$a->t=NULL;$a->p[]=['key'=>$c,'depth'=>$d,'rows'=>$a->y,'asked'=>FALSE];}$l=$q?$a->E[$c]:$t($ctx);if($l===NULL){$a->m=NULL;if($a->z!==NULL){$a->eh($a->z);return'back';}$a->i=TRUE;return'cancelled';}$a->c[$c]=$l;$a->i=TRUE;$a->m($l,$a->o);$a->m=NULL;if(!$a->bg($k,$a->c)){$a->by($k);continue;}$r=$d+1;$v=$a->a().$a->dd($r,$a->o).$a->a();$a->e([$v]);$w=$i?$f:[...$f,'numbering'=>FALSE];$s=$a->di($k,$r,$w,$o);if($s!=='done'){return $s;}}return'done';}}interface PromptyStepInterface{public function key():string;public function widget():string;public function arguments(array $results):array;public function condition(array $results):bool;}class PromptyFlow{protected array $f=[[]];protected array $j=[];protected array $T=[];protected?string $O=NULL;protected $U;protected \Closure $V;public function __construct(\Closure $runner){$this->V=$runner;}public function intro(string|callable $message):static{$this->U=$message;return $this;}public function section(string $title,string $description=''):static{$b=$title;$a=$this;if($a->j!==[]){throw new \LogicException(sprintf('Section "%s" is among the children of step "%s". A section heads top-level steps, so close the children with end() first.',$b,$a->j[count($a->j)-1]));}if(trim($b)===''){throw new \InvalidArgumentException('A section must have a title: it is the heading drawn above its steps.');}return $a->bz(['__section'=>$b,'__description'=>$description,'__condition'=>NULL]);}public function note(string|\Closure $message,string|\Closure $type='info'):static{return $this->bz(['__note'=>$message,'__type'=>$type,'__condition'=>NULL]);}public function text(string $key,string|\Closure $label,string|\Closure $default='',string|\Closure $placeholder='',string|\Closure $description='',string|\Closure $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string|\Closure $required=FALSE,?callable $validate=NULL,):static{$a=['label'=>$label,'default'=>$default,'placeholder'=>$placeholder,'description'=>$description,'help'=>$help,'discovered'=>$discovered,'required'=>$required,];$b=['transform'=>$transform,'validate'=>$validate];return $this->y($key,Prompty::text(...),$a,$b);}public function select(string $key,string|\Closure $label,array|\Closure $options=[],string|\Closure $default='',string|\Closure $description='',array|\Closure $hints=[],int|\Closure|null $scroll=NULL,string|\Closure $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string|\Closure $required=FALSE,?callable $validate=NULL,):static{$a=['label'=>$label,'options'=>$options,'default'=>$default,'description'=>$description,'hints'=>$hints,'scroll'=>$scroll,'help'=>$help,'discovered'=>$discovered,'required'=>$required,];$b=['transform'=>$transform,'validate'=>$validate];return $this->y($key,Prompty::select(...),$a,$b);}public function multiselect(string $key,string|\Closure $label,array|\Closure $options=[],array|\Closure $default=[],string|\Closure $description='',array|\Closure $hints=[],int|\Closure|null $scroll=NULL,string|\Closure $order='options',string|\Closure $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string|\Closure $required=FALSE,?callable $validate=NULL,):static{$a=['label'=>$label,'options'=>$options,'default'=>$default,'description'=>$description,'hints'=>$hints,'scroll'=>$scroll,'help'=>$help,'discovered'=>$discovered,'required'=>$required,];$b=['order'=>$order,'transform'=>$transform,'validate'=>$validate];return $this->y($key,Prompty::multiselect(...),$a,$b);}public function suggest(string $key,string|\Closure $label,array|\Closure $options=[],string|\Closure $default='',string|\Closure $placeholder='',string|\Closure $description='',int|\Closure|null $scroll=NULL,string|\Closure $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string|\Closure $required=FALSE,?callable $validate=NULL,):static{$a=['label'=>$label,'default'=>$default,'placeholder'=>$placeholder,'description'=>$description,'scroll'=>$scroll,'help'=>$help,'discovered'=>$discovered,'required'=>$required,];$b=['options'=>$options,'transform'=>$transform,'validate'=>$validate];return $this->y($key,Prompty::suggest(...),$a,$b);}public function confirm(string $key,string|\Closure $label,bool|\Closure $default=TRUE,string|\Closure $description='',bool|\Closure $cancel_on_no=FALSE,string|\Closure $help='',mixed $discovered=NULL,?callable $transform=NULL,bool|string|\Closure $required=FALSE,?callable $validate=NULL,):static{$a=['label'=>$label,'default'=>$default,'description'=>$description,'cancel_on_no'=>$cancel_on_no,'help'=>$help,'discovered'=>$discovered,'required'=>$required,];$b=['transform'=>$transform,'validate'=>$validate];return $this->y($key,Prompty::confirm(...),$a,$b);}public function pause(string $key,string|\Closure $label,string|\Closure $description='',string|\Closure $help='',bool|\Closure $enter_only=FALSE,bool|\Closure $erase=FALSE,):static{$a=['label'=>$label,'description'=>$description,'help'=>$help,'enter_only'=>$enter_only,'erase'=>$erase,];return $this->y($key,Prompty::pause(...),$a);}public function task(string $key,string|\Closure $label,callable $action,string|callable $hint='',string|callable $success='',string|callable $failure='',bool|\Closure $stream=FALSE,):static{$a=static fn(array $b):\Closure=>static fn():mixed=>$action($b);$c=['label'=>$label,'action'=>$a,'stream'=>$stream];$d=['hint'=>$hint,'success'=>$success,'failure'=>$failure];return $this->y($key,Prompty::task(...),$c,$d,static fn(mixed $e):bool=>$e!==FALSE);}public function add(PromptyStepInterface $step):static{$b=$step;$a=$b->key();$f=static function(array $ctx)use($b,$a):mixed{$c=['text'=>Prompty::text(...),'select'=>Prompty::select(...),'multiselect'=>Prompty::multiselect(...),'suggest'=>Prompty::suggest(...),'confirm'=>Prompty::confirm(...),];$d=$b->widget();if(!isset($c[$d])){throw new \UnexpectedValueException(sprintf('Step "%s" names the widget "%s". A step provider names 1 of: %s.',$a,$d,implode(', ',array_keys($c))));}$g=$ctx['results'];$e=$b->arguments($g);if(array_key_exists('ctx',$e)){throw new \UnexpectedValueException(sprintf('The arguments of step "%s" include "ctx". The flow passes the context to the widget itself.',$a));}if(!is_string($e['label']??NULL)){throw new \UnexpectedValueException(sprintf('The arguments of step "%s" have no string "label". A step provider returns named arguments, such as [\'label\' => \'Dessert\'].',$a));}return static::dl($c[$d],$e,$ctx);};return $this->dm($a,$f,$b->condition(...));}public function when(callable $condition):static{$a=$this;$b=count($a->f)-1;$c=array_key_last($a->f[$b]);if($c===NULL){throw new \LogicException($a->dn('when() sets the condition of the step added before it'));}$a->f[$b][$c]['__condition']=$condition;return $a;}public function unnumbered():static{$a=$this;$b=$a->dp('unnumbered()','leaves out the number of the step added before it','Only a step has a number.');$a->f[count($a->f)-1][$b]['__numbered']=FALSE;return $a;}public function children():static{$a=$this;$c=$a->dp('children()','opens a scope under the step added before it','Only a step takes children.');$b=$a->f[count($a->f)-1][$c];$d=$b['__key'];$e=$b['__children'];$a->j[]=$d;$a->f[]=$e;return $a;}public function end():static{$a=$this;if($a->j===[]){throw new \LogicException($a->O===NULL?'end() closes a scope opened with children(), and none is open.':sprintf('end() after step "%s" closes a scope opened with children(), and none is open.',$a->O));}$d=array_pop($a->f);array_pop($a->j);$b=count($a->f)-1;$c=array_key_last($a->f[$b]);if($c!==NULL){$a->f[$b][$c]['__children']=$d;}return $a;}public function run(string|callable|null $intro=NULL,string|callable|null $outro=NULL,string|callable|null $cancelled=NULL,string|callable|null $failed=NULL,bool|string $numbering=FALSE,?array $symbols_unicode=NULL,?array $symbols_ascii=NULL,?array $colors=NULL,?array $spacing=NULL,?array $labels=NULL,?bool $unicode=NULL,?bool $ansi=NULL,?string $env_prefix=NULL,?array $truthy=NULL,?array $falsy=NULL,mixed $output=NULL,bool|string|null $interactive=NULL,?int $scroll=NULL,?int $width=NULL,?bool $legend=NULL,?string $back_key=NULL,):?array{$a=$this;if($a->j!==[]){throw new \LogicException(sprintf('The children of step "%s" are still open. Close them with end() before run().',$a->j[count($a->j)-1]));}$b=['intro'=>$intro??$a->U,'outro'=>$outro,'cancelled'=>$cancelled,'failed'=>$failed,'numbering'=>$numbering,'symbols_unicode'=>$symbols_unicode,'symbols_ascii'=>$symbols_ascii,'colors'=>$colors,'spacing'=>$spacing,'labels'=>$labels,'unicode'=>$unicode,'ansi'=>$ansi,'env_prefix'=>$env_prefix,'truthy'=>$truthy,'falsy'=>$falsy,'output'=>$output,'interactive'=>$interactive,'scroll'=>$scroll,'width'=>$width,'legend'=>$legend,'back_key'=>$back_key,];return($a->V)($a->f[0],$b);}protected function y(string $f,\Closure $c,array $d,array $e=[],?\Closure $b=NULL):static{$g=static function(array $ctx)use($c,$d,$e,$b):mixed{$h=$ctx['results'];$i=array_map(static fn(mixed $a):mixed=>$a instanceof \Closure?$a($h):$a,$d);$a=static::dl($c,[...$i,...$e],$ctx);return $b instanceof \Closure?$b($a):$a;};return $this->dm($f,$g);}protected static function dl(\Closure $a,array $b,array $ctx):mixed{return $a(...$b,ctx:$ctx);}protected function dm(string $a,\Closure $c,?callable $d=NULL):static{$b=$this;if($a===''){throw new \InvalidArgumentException('A step must have a key: it names the answer in the results and the variable the answer can come from.');}if(isset($b->T[$a])){throw new \InvalidArgumentException(sprintf('Step "%s" appears more than once in the flow. Each answer is stored under its step key, so a later step would overwrite the earlier answer in the results.',$a));}$b->T[$a]=TRUE;$b->O=$a;return $b->bz(['__key'=>$a,'__call'=>$c,'__children'=>[],'__condition'=>$d,'__numbered'=>TRUE,]);}protected function bz(array $a):static{$this->f[count($this->f)-1][]=$a;return $this;}protected function dp(string $b,string $g,string $d):int{$e=$this->f[count($this->f)-1];$c=array_key_last($e);if($c===NULL){throw new \LogicException($this->dn($b.' '.$g));}$a=$e[$c];if(!isset($a['__key'])){$h=isset($a['__section'])?'section':'note';$f=$a['__section']??$a['__note'];throw new \LogicException(is_string($f)?sprintf('%s follows the %s "%s". %s',$b,$h,$f,$d):sprintf('%s follows a note. %s',$b,$d));}return $c;}protected function dn(string $a):string{if($this->j===[]){return $a.', and the flow has no step yet.';}return sprintf('%s, and the children of step "%s" have no step yet.',$a,$this->j[count($this->j)-1]);}}
// @embed-end
// phpcs:enable

/**
 * Main functionality.
 *
 * @param array<string> $argv
 *   Array of arguments.
 *
 * @return int
 *   The exit code.
 */
function main(array $argv): int {
  if (array_intersect(['help', '--help', '-h', '-?'], $argv)) {
    print_help($argv[0] ?? TEMPLATE_INSTALLER);

    return 0;
  }

  if (in_array('--version', $argv, TRUE)) {
    print_version();

    return 0;
  }

  if (($argv[1] ?? '') === 'github') {
    return github_command(array_slice($argv, 2));
  }

  $dir = (string) getcwd();

  $entries = directory_entries($dir, __FILE__);

  if ($entries === []) {
    return install_from_archive($dir, __FILE__, array_slice($argv, 1));
  }

  // The prompts rewrite the template in place, so a directory without it gets
  // nothing but the placeholder logo.
  if (!is_file('your_extension.info.yml')) {
    // A large directory, such as a home directory, would flood the message.
    $listed = array_slice($entries, 0, 5);

    if (count($entries) > 5) {
      $listed[] = sprintf('%d more', count($entries) - 5);
    }

    throw new \Exception(sprintf('The current directory holds no copy of the template and is not empty: %s. Run the installer from the root of a copy of the template, or in an empty directory to download the template there.', join_list($listed)));
  }

  $branches = parse_branch_list((string) getenv('INSTALL_BRANCHES'));
  $repository = parse_github_repository((string) getenv('INSTALL_GITHUB_REPOSITORY'));

  $flow = Prompty::flow()
    ->text('name', 'Extension name', default: 'My Extension', description: 'The human-readable name that Drupal shows in its admin pages and the README uses as its title.')
    ->text(
      'machine_name',
      'Machine name',
      default: static fn(array $answers): string => convert_string((string) $answers['name'], 'file_name'),
      description: 'Files, classes and services are renamed after it. It starts with a lowercase letter and holds only lowercase letters, digits and underscores.',
      validate: machine_name_error(...),
    )
    ->select('type', 'Extension type', options: extension_type_options(), description: 'The installer keeps only the files that this type uses.', hints: extension_type_hints())
    ->multiselect(
      'drupal_version',
      'Target Drupal versions',
      options: drupal_version_options(),
      default: drupal_version_default(),
      description: 'CI runs against every selected major. Check any other major you also support.',
      required: 'Select at least 1 Drupal version.',
    )
    ->multiselect(
      'command_wrapper',
      'Command wrapper',
      options: command_wrapper_options(),
      description: "Short commands that your project's contributors run to build, lint and test it. Select 1, both to let each contributor use the one they have, or neither to run the tooling commands directly.",
      hints: command_wrapper_hints(),
    )
    ->multiselect(
      'tools',
      'Tools',
      options: tool_options(),
      default: static fn(array $answers): array => tool_default((string) $answers['type']),
      description: static fn(array $answers): string => $answers['type'] === 'theme' ? 'All tools are included by default. Uncheck any to remove from your project.' : 'All tools but SDC Devel are included by default. Check or uncheck any to change your project.',
      hints: tool_hints(),
    )
    ->confirm(
      'renovate_automerge',
      'Automerge Renovate updates',
      default: TRUE,
      description: 'GitHub merges each Renovate pull request after it meets the branch protection rules, such as required checks. On a branch with no required checks, it can merge as soon as the pull request opens.',
    )
    ->when(static fn(array $answers): bool => in_array('renovate', (array) $answers['tools'], TRUE))
    ->confirm(
      'examples',
      'Keep example lifecycle scripts',
      default: FALSE,
      description: 'Sample hooks that only print a marker line when each build phase runs. Keep them as a starting point for your own scripts.',
    )
    ->confirm(
      'devcontainer',
      'Add a dev container',
      default: FALSE,
      description: 'A .devcontainer/devcontainer.json for Codespaces, DevPod and VS Code. It starts an image with PHP, Composer, Node.js and Chromium, so the build needs nothing installed on your machine.',
    )
    ->confirm(
      'agents',
      'Keep AI agent files',
      default: TRUE,
      description: 'AGENTS.md, CLAUDE.md and .claude/settings.json tell AI coding agents, such as Claude Code, how to build, check and update the project.',
    )
    ->confirm(
      'github',
      'Configure the GitHub repository',
      default: FALSE,
      description: sprintf('Apply the repository settings, labels, security settings, release environment and rulesets on GitHub with the token in %s. It can create the repository and push the project.', GITHUB_TOKEN_VARIABLE),
    )
    ->when(static fn(): bool => github_token() !== '')
    ->children();

  github_prompts($flow, static fn(array $answers): string => $repository ?? origin_github_repository() ?? github_default_repository((string) $answers['machine_name']), TRUE, static fn(array $answers): bool => $answers['github'] === TRUE)
    ->end()
    ->confirm('remove_self', 'Remove this script', description: 'Deletes install.php when the installation finishes. Your project has no use for it afterwards.')
    ->confirm('proceed', 'Proceed with installation', cancel_on_no: TRUE);

  foreach (install_steps() as $step => [$label, $action]) {
    $flow->task($step, $label, static fn(array $answers): string => $action(install_settings($answers, $branches, $repository)), success: static fn(string $message): string => $message)->unnumbered();
  }

  // The GitHub step changes only the repository on GitHub, so it runs once the
  // project files are final, and the initial commit holds them. A failure
  // leaves the project in place: an installer in an empty directory removes
  // the project of a failed install.
  $flow->task('install_github', 'Configuring the GitHub repository', static fn(array $answers): array => github_install_step(github_settings($answers)), success: static fn(array $lines): string => github_lines_failed($lines) ? 'GitHub repository setup finished with errors' : 'Configured the GitHub repository')
    ->when(static fn(array $answers): bool => ($answers['github'] ?? NULL) === TRUE)
    ->unnumbered();

  try {
    $results = $flow
      ->note(static fn(array $answers): string => next_steps((array) $answers['command_wrapper'], github_committed()))
      ->run(
        // An installer that downloaded the template has drawn the intro.
        intro: getenv('INSTALL_DOWNLOADED') === '1' ? NULL : 'Eddy - Drupal extension scaffold',
        outro: static fn(array $answers): string => sprintf('%s (%s) is ready.', $answers['name'], $answers['machine_name']),
        cancelled: 'Cancelled.',
        failed: 'Failed.',
        numbering: TRUE,
        env_prefix: 'INSTALL_',
        // Without a terminal, a prompt that no variable answers takes its
        // default.
        interactive: 'auto',
      );
  }
  catch (\Exception $exception) {
    if (!Prompty::isDrawn($exception)) {
      throw $exception;
    }

    return 1;
  }

  return $results === NULL ? 1 : 0;
}

/**
 * Define the selectable extension types.
 *
 * @return array<string, string>
 *   Map of extension type to its label.
 */
function extension_type_options(): array {
  return [
    'module' => 'Module',
    'theme' => 'Theme',
  ];
}

/**
 * Define the hints shown under the focused extension type.
 *
 * @return array<string, string>
 *   Map of extension type to its hint.
 */
function extension_type_hints(): array {
  return [
    'module' => 'Adds features to a site through services, routes, forms and configuration.',
    'theme' => 'Sets how a site looks through Twig templates, CSS and JavaScript.',
  ];
}

/**
 * Define the selectable command wrappers.
 *
 * @return array<string, string>
 *   Map of command wrapper to its label.
 */
function command_wrapper_options(): array {
  return [
    'ahoy' => 'Ahoy',
    'makefile' => 'Makefile',
  ];
}

/**
 * Define the hints shown under the focused command wrapper.
 *
 * @return array<string, string>
 *   Map of command wrapper to its hint.
 */
function command_wrapper_hints(): array {
  return [
    'ahoy' => 'Adds .ahoy.yml for commands such as "ahoy build" and "ahoy test". Contributors install Ahoy to run them.',
    'makefile' => 'Adds a Makefile for commands such as "make build" and "make test". Most macOS and Linux systems already have Make.',
  ];
}

/**
 * Define the selectable development tools.
 *
 * @return array<string, string>
 *   Map of tool machine name to its label.
 */
function tool_options(): array {
  return [
    'phpcs' => 'PHPCS',
    'phpstan' => 'PHPStan',
    'rector' => 'Rector',
    'twigcs' => 'Twig CS Fixer',
    'sdc_devel' => 'SDC Devel',
    'eslint' => 'ESLint',
    'stylelint' => 'Stylelint',
    'cspell' => 'CSpell',
    'jest' => 'Jest',
    'phpunit' => 'PHPUnit',
    'functional_javascript' => 'FunctionalJavascript tests',
    'renovate' => 'Renovate',
    'audit' => 'Audit',
    'release_drafter' => 'Release Drafter',
    'assign_author' => 'Assign author',
    'pr_template' => 'Pull request template',
  ];
}

/**
 * Define the hints shown under the focused development tool.
 *
 * @return array<string, string>
 *   Map of tool machine name to its hint.
 */
function tool_hints(): array {
  return [
    'phpcs' => 'Checks and fixes PHP against the Drupal, DrupalPractice, DrevOps and PHPCompatibility coding standards.',
    'phpstan' => 'Finds bugs in PHP through static analysis, with Drupal-aware rules.',
    'rector' => 'Rewrites deprecated Drupal code and applies PHP upgrade and code quality sets.',
    'twigcs' => 'Checks and fixes the formatting of Twig templates.',
    'sdc_devel' => 'Validates the Single Directory Components in components/ on the provisioned site.',
    'eslint' => 'Checks and fixes JavaScript, with Prettier formatting.',
    'stylelint' => 'Checks and fixes CSS.',
    'cspell' => 'Checks spelling across the code and documentation.',
    'jest' => 'Runs the JavaScript unit tests.',
    'phpunit' => 'Runs the PHP tests in tests/src.',
    'functional_javascript' => 'Runs browser tests in Chrome, locally or in a Selenium container.',
    'renovate' => 'Opens pull requests that update npm packages, GitHub Actions and other pinned versions.',
    'audit' => 'Uploads OpenSSF Scorecard, CodeQL and Semgrep results to GitHub code scanning.',
    'release_drafter' => 'Keeps a draft GitHub release listing the pull requests merged since the last release.',
    'assign_author' => 'Assigns each pull request without an assignee to its author.',
    'pr_template' => 'Prefills the description of each new pull request.',
  ];
}

/**
 * Define the tools pre-selected in the installation prompt.
 *
 * Themes ship Single Directory Components far more often than modules, so
 * SDC Devel starts checked for a theme only.
 *
 * @param string $type
 *   The extension type: 'module' or 'theme'.
 *
 * @return array<int, string>
 *   The machine names of the tools to start checked.
 */
function tool_default(string $type): array {
  $tools = array_keys(tool_options());

  return $type === 'theme' ? $tools : array_values(array_diff($tools, ['sdc_devel']));
}

/**
 * Check a machine name.
 *
 * @param string $machine_name
 *   The machine name.
 *
 * @return string|null
 *   The reason the machine name is not valid, or NULL when it is.
 */
function machine_name_error(string $machine_name): ?string {
  if ($machine_name === '') {
    return 'Machine name is required.';
  }

  if (!preg_match('/^[a-z][a-z0-9_]*$/', $machine_name)) {
    return 'Machine name must start with a lowercase letter and contain only lowercase letters, digits, and underscores.';
  }

  return NULL;
}

/**
 * Build the installation settings from the answers to the prompts.
 *
 * @param array $answers
 *   The answers, keyed by prompt.
 * @param array<int, string> $branches
 *   The branches the shipped workflows run on, or an empty array to read them
 *   from the committed workflow.
 * @param string|null $repository
 *   The GitHub repository the README badges name, as 'owner/name', or NULL to
 *   read it from the 'origin' remote.
 *
 * @return array
 *   The settings that the steps of 'install_steps()' take: 'name',
 *   'machine_name', 'type', 'drupal_versions', 'command_wrapper',
 *   'tools_remove', 'renovate_automerge', 'remove_examples',
 *   'remove_devcontainer', 'remove_agents', 'remove_self', 'branches' and
 *   'repository'.
 */
function install_settings(array $answers, array $branches, ?string $repository): array {
  return [
    'name' => (string) $answers['name'],
    'machine_name' => (string) $answers['machine_name'],
    'type' => (string) $answers['type'],
    'drupal_versions' => array_map(strval(...), (array) $answers['drupal_version']),
    'command_wrapper' => array_map(strval(...), (array) $answers['command_wrapper']),
    'tools_remove' => array_values(array_diff(array_keys(tool_options()), (array) $answers['tools'])),
    // A project without Renovate skips the prompt, which answers NULL.
    'renovate_automerge' => ($answers['renovate_automerge'] ?? TRUE) !== FALSE,
    // The prompt asks whether to keep the example scripts.
    'remove_examples' => !$answers['examples'],
    // The prompt asks whether to add the dev container.
    'remove_devcontainer' => !$answers['devcontainer'],
    // The prompt asks whether to keep the agent files.
    'remove_agents' => !$answers['agents'],
    'remove_self' => (bool) $answers['remove_self'],
    'branches' => $branches,
    // A configured GitHub repository is the one the badges name.
    'repository' => parse_github_repository((string) ($answers['github_repository'] ?? '')) ?? $repository,
  ];
}

/**
 * Render the next steps for a new project.
 *
 * @param array<string> $command_wrapper
 *   The selected command wrappers.
 * @param bool $committed
 *   Whether the installer committed the project, as it does for a GitHub
 *   repository it creates.
 *
 * @return string
 *   The next steps, 1 per line.
 */
function next_steps(array $command_wrapper, bool $committed = FALSE): string {
  $binaries = array_values(array_intersect_key(command_wrapper_binaries(), array_flip($command_wrapper)));
  $binary = $binaries[0] ?? NULL;

  $lines = ['Next steps:'];

  if (!$committed) {
    $lines[] = sprintf('  %d. Commit: git init && git add -A && git commit -m "Initial commit."', count($lines));
  }

  if ($binary === NULL) {
    $lines[] = sprintf('  %d. Build and check: follow the commands in CONTRIBUTING.md', count($lines));
  }
  else {
    $lines[] = sprintf('  %d. Build: %s build', count($lines), $binary);
    $lines[] = sprintf('  %1$d. Check: %2$s lint && %2$s test', count($lines), $binary);
  }

  $lines[] = sprintf('  %d. Docs: https://eddy.drevops.com', count($lines));

  return implode("\n", $lines);
}

/**
 * Define the selectable Drupal major versions.
 *
 * The canonical list of supported majors, used both to build the
 * installation prompt and to prune deselected majors in 'process()'.
 *
 * Extending support takes a new entry here and '#;< DRUPAL_<major>' blocks
 * wherever the existing majors have them. '.eddy/CLAUDE.md' lists every step.
 *
 * @return non-empty-array<int, string>
 *   Map of major version to its human-readable label. PHP casts the
 *   numeric-string keys to integers.
 */
function drupal_version_options(): array {
  return [
    '11' => 'Drupal 11',
    '12' => 'Drupal 12',
  ];
}

/**
 * Define the Drupal majors pre-selected in the installation prompt.
 *
 * A new extension targets current Drupal, so only the newest stable major
 * starts checked; older majors and a pre-release major are opted into. The
 * highest of these majors is the newest one with a stable release, which the
 * tooling's 'DRUPAL_STABLE_MAJOR' names as well.
 *
 * @return non-empty-array<int, string>
 *   The majors to start checked.
 */
function drupal_version_default(): array {
  return ['12'];
}

/**
 * Define the 'core_version_requirement' constraint of each Drupal major.
 *
 * A major starts at its lowest release with security support.
 *
 * @return non-empty-array<int, string>
 *   Map of Drupal major to its Composer constraint. PHP casts the
 *   numeric-string keys to integers.
 */
function drupal_version_constraints(): array {
  return [
    '11' => '^11.4',
    '12' => '^12',
  ];
}

/**
 * Define the PHP versions that each Drupal major supports.
 *
 * The 'test' matrix of '.github/workflows/test.yml' runs each major on the
 * lowest and the highest of its versions.
 *
 * @return non-empty-array<int, non-empty-list<string>>
 *   Map of Drupal major to its PHP versions, in ascending order. PHP casts the
 *   numeric-string keys to integers.
 */
function drupal_version_php_versions(): array {
  return [
    '11' => ['8.3', '8.4', '8.5'],
    '12' => ['8.5'],
  ];
}

/**
 * Define the removal footprint of each extension type beyond its blocks.
 *
 * An 'EXTENSION_<TYPE>' block holds the lines that only that type has. 'files'
 * lists the template files that only that type uses.
 *
 * The example extension is a module, so the files of its service, its settings
 * form and their tests are the module's. A theme's own file is its '.theme'
 * file.
 *
 * '.eddy/CLAUDE.md' describes what a theme keeps.
 *
 * @return array<string, array{
 *   files: list<string>,
 *   }>
 *   Map of extension type to its removal specification.
 */
function extension_type_specs(): array {
  return [
    'module' => [
      'files' => [
        'your_extension.install',
        'your_extension.links.menu.yml',
        'your_extension.module',
        'your_extension.routing.yml',
        'your_extension.services.yml',
        'config/schema/your_extension.schema.yml',
        'src/Form/YourExtensionForm.php',
        'src/YourExtensionService.php',
        'tests/src/Functional/YourExtensionFunctionalTest.php',
        'tests/src/Kernel/YourExtensionFormKernelTest.php',
        'tests/src/Kernel/YourExtensionHooksKernelTest.php',
        'tests/src/Kernel/YourExtensionServiceKernelTest.php',
        'tests/src/Unit/YourExtensionServiceUnitTest.php',
      ],
    ],
    'theme' => [
      'files' => ['your_extension.theme', 'tests/src/Unit/YourExtensionPreprocessUnitTest.php'],
    ],
  ];
}

/**
 * Print help.
 *
 * @param string $script
 *   The path of the installer, as it was run.
 */
function print_help(string $script = TEMPLATE_INSTALLER): void {
  $out = <<<EOF
Eddy - project installation.
----------------------------

Usage:
  php {$script}
  php {$script} github
  php {$script} github --dry-run

Run it from the root of a copy of the template. In an empty directory, it
downloads its own version of the template first.

The github command configures the GitHub repository of an existing project
and leaves its files untouched. It needs EDDY_GITHUB_TOKEN.

Options:
  --help                This help.
  --version             The Eddy version that the installer installs.
  --dry-run             With the github command: read the selected settings,
                        change nothing and print 1 line per difference on
                        stdout. Exits with 0 when the repository matches and
                        with 2 when the plan holds a difference or a setting
                        the token can't read.

Environment variables (to pre-fill prompts):
  Without a terminal, such as in CI, each prompt without its variable takes
  its default.

  INSTALL_NAME            Extension name. Defaults to My Extension.
  INSTALL_MACHINE_NAME    Extension machine name. Defaults to the extension
                          name in lowercase, with underscores for spaces.
  INSTALL_TYPE            Extension type: module or theme. Defaults to module.
  INSTALL_DRUPAL_VERSION  Target Drupal majors: comma-separated (e.g. 12).
                          Drupal 12 is targeted by default; CI runs against
                          every selected major. One or more of: 11, 12.
  INSTALL_COMMAND_WRAPPER Command wrapper: ahoy, makefile, or both
                          (comma-separated). Defaults to neither.
  INSTALL_TOOLS           Tools to keep: comma-separated. All are kept by
                          default, apart from sdc_devel for a module; list
                          only the ones to keep to drop the rest. One or more
                          of: phpcs, phpstan, rector, twigcs, sdc_devel,
                          eslint, stylelint, cspell, jest, phpunit,
                          functional_javascript, renovate, audit,
                          release_drafter, assign_author, pr_template.
  INSTALL_RENOVATE_AUTOMERGE
                          Automerge Renovate updates: true or false. Defaults
                          to true. Read only when Renovate is kept.
  INSTALL_EXAMPLES        Keep example lifecycle scripts: true or false. They
                          are removed by default.
  INSTALL_DEVCONTAINER    Add a dev container: true or false. It is left out
                          by default.
  INSTALL_AGENTS          Keep AI agent files (AGENTS.md, CLAUDE.md and
                          .claude/settings.json): true or false. They are kept
                          by default.
  INSTALL_GITHUB          Configure the GitHub repository: true or false.
                          Defaults to false. Read only when EDDY_GITHUB_TOKEN
                          is set.
  INSTALL_GITHUB_REPOSITORY
                          GitHub repository to configure, as owner/name
                          (e.g. drevops/eddy). The README badges name it too.
                          Defaults to the GitHub origin remote of the clone
                          this directory is the root of, or to the token's
                          login and the machine name. Without the GitHub
                          setup, the badges default to the machine name.
  INSTALL_GITHUB_CREATE   Create the repository when it does not exist or
                          holds no commits, then commit the project and push
                          it: true or false. Defaults to true in an
                          installation and to false in the github command.
  INSTALL_GITHUB_VISIBILITY
                          Visibility of a created repository: public or
                          private. Defaults to public.
  INSTALL_GITHUB_SETTINGS Repository settings to apply: comma-separated. All
                          are applied by default. One or more of: general,
                          labels, security, immutable_releases,
                          release_environment, tag_ruleset, branch_ruleset.
  INSTALL_GITHUB_LABELS_PRUNE
                          Delete labels not in the list: true or false.
                          Defaults to false.
  INSTALL_REMOVE_SELF     Remove this script: true or false. Defaults to true.
  INSTALL_PROCEED         Proceed with installation: true or false. Defaults
                          to true.

Other environment variables:
  EDDY_GITHUB_TOKEN       GitHub token of the repository setup. Only this
                          variable is read, never GITHUB_TOKEN.
  INSTALL_BRANCHES        Branches the workflows run on: comma-separated names
                          or patterns (e.g. 1.x,2.x or main,[0-9]+.x).
                          Defaults to the push branches of the committed
                          .github/workflows/test.yml, or to [0-9]+.x after
                          the default branch of origin and the current
                          branch that [0-9]+.x doesn't match.
  INSTALL_GITHUB_API_URL  GitHub REST API URL. Defaults to
                          https://api.github.com.
  INSTALL_GITHUB_URL      URL that git pushes a created repository to.
                          Defaults to https://github.com.
  INSTALL_TEMPLATE_ARCHIVE
                          The .tar.gz archive to download in an empty
                          directory, as a URL or a path, with the template in
                          1 top-level directory, as GitHub builds it. Defaults
                          to the release archive of the installer's version,
                          or to the GitHub archive of a version without one.
  INSTALL_TEMPLATE_ARCHIVE_SHA256
                          The SHA-256 checksum that the archive in
                          INSTALL_TEMPLATE_ARCHIVE must match. Without it, the
                          installer warns that the archive is not verified.

EOF;
  print $out;
}

/**
 * Print the version of the template that the installer installs.
 *
 * A copy without a version, such as a clone's, prints 'development'.
 */
function print_version(): void {
  print (template_version(TEMPLATE_VERSION) ?? 'development') . "\n";
}

/**
 * Process the project installation.
 *
 * @param string $extension_name
 *   The human-readable extension name.
 * @param string $extension_machine_name
 *   The machine name of the extension.
 * @param string $extension_type
 *   The extension type (module or theme).
 * @param array<string> $drupal_versions
 *   The selected Drupal major versions to target (e.g. '10', '11').
 * @param array<string> $command_wrapper
 *   The selected command wrappers ('ahoy', 'makefile', or both).
 * @param array<string> $tools_remove
 *   The machine names of the development tools to remove.
 * @param bool $remove_examples
 *   Whether to remove the example lifecycle scripts.
 * @param bool $remove_self
 *   Whether to remove this script.
 * @param array<int, string> $branches
 *   The branches the shipped workflows run on, or an empty array to read them
 *   from the committed workflow.
 * @param string|null $repository
 *   The GitHub repository the README badges name, as 'owner/name', or NULL to
 *   read it from the 'origin' remote.
 * @param bool $remove_devcontainer
 *   Whether to remove the dev container.
 * @param bool $renovate_automerge
 *   Whether Renovate merges its updates automatically.
 * @param bool $remove_agents
 *   Whether to remove the agent files.
 */
function process(string $extension_name, string $extension_machine_name, string $extension_type, array $drupal_versions, array $command_wrapper, array $tools_remove, bool $remove_examples, bool $remove_self, array $branches = [], ?string $repository = NULL, bool $remove_devcontainer = TRUE, bool $renovate_automerge = TRUE, bool $remove_agents = FALSE): void {
  // Validate required values.
  if ($extension_name === '') {
    throw new \Exception('Name is required.');
  }

  $machine_name_error = machine_name_error($extension_machine_name);

  if ($machine_name_error !== NULL) {
    throw new \Exception($machine_name_error);
  }

  if ($extension_type === '') {
    throw new \Exception('Type is required.');
  }

  if (!array_key_exists($extension_type, extension_type_specs())) {
    throw new \Exception(sprintf('Unsupported extension type: %s.', $extension_type));
  }

  if ($drupal_versions === []) {
    throw new \Exception('At least one Drupal version is required.');
  }

  // Normalize both sides to strings: PHP casts numeric-string array keys to
  // integers, so 'array_keys()' returns ints that would never strictly match
  // the string selection.
  $supported_majors = array_map(strval(...), array_keys(drupal_version_options()));
  $selected_majors = array_map(strval(...), $drupal_versions);
  $unsupported_majors = array_diff($selected_majors, $supported_majors);

  if ($unsupported_majors !== []) {
    throw new \Exception(sprintf('Unsupported Drupal version: %s.', implode(', ', $unsupported_majors)));
  }

  $settings = [
    'name' => $extension_name,
    'machine_name' => $extension_machine_name,
    'type' => $extension_type,
    'drupal_versions' => $selected_majors,
    'command_wrapper' => $command_wrapper,
    'tools_remove' => $tools_remove,
    'renovate_automerge' => $renovate_automerge,
    'remove_examples' => $remove_examples,
    'remove_devcontainer' => $remove_devcontainer,
    'remove_agents' => $remove_agents,
    'remove_self' => $remove_self,
    'branches' => $branches,
    'repository' => $repository,
  ];

  foreach (install_steps() as [, $action]) {
    $action($settings);
  }
}

/**
 * Define the steps that turn the template into the extension, in order.
 *
 * Each step takes the settings that 'install_settings()' builds and returns
 * the line that reports what it did, or an empty string for none.
 *
 * @return array<string, array{string, \Closure(array): string}>
 *   Map of step key to its label and its action.
 */
function install_steps(): array {
  return [
    'install_agents' => ['Setting up the agent files', install_agents(...)],
    'install_drupal_versions' => ['Targeting the Drupal versions', install_drupal_versions(...)],
    'install_command_wrapper' => ['Setting up the command wrappers', install_command_wrapper(...)],
    'install_tools' => ['Removing the unselected tools', install_tools(...)],
    'install_tooling_defaults' => ['Leaving the tool configuration to the tooling', install_tooling_defaults(...)],
    'install_devcontainer' => ['Setting up the dev container', install_devcontainer(...)],
    'install_extension' => ['Renaming the template', install_extension(...)],
    'install_workflow_branches' => ['Setting the workflow branches', install_workflow_branches(...)],
    'install_cleanup' => ['Cleaning up', install_cleanup(...)],
  ];
}

/**
 * Keep the agent files, or remove them.
 *
 * This step runs first, so the later steps find no 'AGENTS.md' to render and
 * no '.claude/settings.json' to trim.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   Whether the project has the agent files.
 */
function install_agents(array $settings): string {
  if (!$settings['remove_agents']) {
    return 'Kept the agent files';
  }

  @unlink('AGENTS.md');
  @unlink('CLAUDE.md');
  @unlink('.claude/settings.json');
  // 'rmdir()' leaves a '.claude' that holds the project's own files.
  @rmdir('.claude');
  remove_tokens_with_content('DEV_AGENTS');

  return 'No agent files';
}

/**
 * Target the selected Drupal majors and record the template version.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The targeted majors.
 *
 * @throws \Exception
 *   When no major is selected.
 */
function install_drupal_versions(array $settings): string {
  // Normalize both sides to strings: PHP casts numeric-string array keys to
  // integers, so 'array_keys()' returns ints that would never strictly match
  // the string selection.
  $supported_majors = array_map(strval(...), array_keys(drupal_version_options()));
  $selected_majors = array_map(strval(...), $settings['drupal_versions']);

  if ($selected_majors === []) {
    throw new \Exception('At least one Drupal version is required.');
  }

  process_drupal_version_text($selected_majors);

  // 'process_drupal_version_text()' finds the majors with a PHPUnit
  // configuration of their own by their files, so the files go after it.
  remove_drupal_versions(array_diff($supported_majors, $selected_majors));

  return join_list(array_intersect_key(drupal_version_options(), array_flip($selected_majors)));
}

/**
 * Keep the selected command wrappers and remove the others.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The kept command wrappers.
 */
function install_command_wrapper(array $settings): string {
  $command_wrapper = $settings['command_wrapper'];

  // Remove unwanted command wrappers and their wrapper-specific documentation
  // blocks (marked with '#;< DEV_AHOY' / '#;< DEV_MAKEFILE').
  if (!in_array('ahoy', $command_wrapper, TRUE)) {
    @unlink('.ahoy.yml');
    remove_tokens_with_content('DEV_AHOY');
  }

  if (!in_array('makefile', $command_wrapper, TRUE)) {
    @unlink('Makefile');
    remove_tokens_with_content('DEV_MAKEFILE');
  }

  // '#;< DEV_COMMAND_WRAPPER' marks documentation for any kept wrapper.
  // '#;< DEV_NO_COMMAND_WRAPPER' marks the direct commands that replace it
  // when no wrapper is kept.
  if ($command_wrapper === []) {
    remove_tokens_with_content('DEV_COMMAND_WRAPPER');
  }
  else {
    remove_tokens_with_content('DEV_NO_COMMAND_WRAPPER');
  }

  process_command_wrapper_text($command_wrapper);

  trim_claude_settings_permissions($command_wrapper);

  $kept = array_intersect_key(command_wrapper_options(), array_flip($command_wrapper));

  return $kept === [] ? 'No command wrapper, so the commands run directly' : 'Kept ' . join_list($kept);
}

/**
 * Remove the unselected development tools, and set Renovate automerge.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The removed tools.
 */
function install_tools(array $settings): string {
  remove_tools($settings['tools_remove']);

  set_renovate_automerge($settings['renovate_automerge']);

  $removed = array_intersect_key(tool_options(), array_flip(add_dependent_tools($settings['tools_remove'])));

  return $removed === [] ? 'Kept every tool' : 'Removed ' . join_list($removed);
}

/**
 * Leave the dev dependencies and the tool configuration to the tooling.
 *
 * The tooling ships every tool configuration file and the npm manifest, and
 * 'eddy-assemble' places each in the build unless the project has its own.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   What the project leaves to the tooling.
 */
function install_tooling_defaults(array $settings): string {
  // Without 'package.json', the project has no npm dependencies to update.
  remove_renovate_manager('npm');

  return 'Left the dev dependencies and the tool configuration to the tooling';
}

/**
 * Keep the dev container, or remove it.
 *
 * Its '#;< DEV_DEVCONTAINER' blocks must go before 'process_internal()'
 * removes the marker lines of the blocks that stay, so this step runs before
 * the template is renamed.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   Whether the project has the dev container.
 */
function install_devcontainer(array $settings): string {
  if (!$settings['remove_devcontainer']) {
    replace_devcontainer_image(array_map(strval(...), $settings['drupal_versions']));
    // 'install_extension()' writes the name after the bulk replacements of
    // 'process_internal()', which would rewrite a name that holds 'Your
    // Extension'.
    replace_devcontainer_name('Your Extension', DEVCONTAINER_NAME_TOKEN);

    return 'Added the dev container';
  }

  remove_dir('.devcontainer');
  remove_tokens_with_content('DEV_DEVCONTAINER');
  remove_renovate_manager('devcontainer');

  return 'No dev container';
}

/**
 * Point the dev container at the image of the selected majors.
 *
 * The template names the image of the lowest PHP version of every supported
 * major, at the tag of an Eddy release, which the project keeps. A patch
 * release can name the images of an earlier release of its minor, so the tag
 * is not always the template version. A digest that Renovate pins after the
 * tag belongs to that image only, so the rendered image has none.
 *
 * @param array<int|string> $majors
 *   The selected Drupal majors.
 */
function replace_devcontainer_image(array $majors): void {
  $file = '.devcontainer/devcontainer.json';
  $content = @file_get_contents($file);

  if ($content === FALSE) {
    return;
  }

  $content = (string) preg_replace_callback(DEVCONTAINER_IMAGE_PATTERN, static fn(array $matches): string => devcontainer_image($majors, $matches['tag']), $content);
  file_put_contents($file, $content);
}

/**
 * Replace the name in the dev container, written as a JSON string.
 *
 * The generic replacements insert a name as it is, so a quote or a backslash
 * in it would break the JSON.
 *
 * @param string $from
 *   The name to replace.
 * @param string $to
 *   The name that replaces it.
 */
function replace_devcontainer_name(string $from, string $to): void {
  $file = '.devcontainer/devcontainer.json';
  $content = @file_get_contents($file);

  if ($content === FALSE) {
    return;
  }

  $encode = static fn(string $name): string => json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
  file_put_contents($file, str_replace('"name": ' . $encode($from), '"name": ' . $encode($to), $content));
}

/**
 * Rename and rewrite the template as the extension.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The extension type and machine name.
 */
function install_extension(array $settings): string {
  process_readme($settings['name']);

  // 'extension_type_specs()' names the template files, so they go before
  // 'process_internal()' renames them.
  remove_extension_types(extension_types_remove($settings['type']));

  process_extension_type_text($settings['type']);

  // The running installer stays until 'install_cleanup()' removes it.
  process_internal($settings['name'], $settings['machine_name'], $settings['type'], $settings['repository'] ?? origin_github_repository(), __FILE__);

  replace_devcontainer_name(DEVCONTAINER_NAME_TOKEN, $settings['name']);

  return sprintf('Named the %s %s', $settings['type'], $settings['machine_name']);
}

/**
 * Set the branches that the shipped workflows run on.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   The branches.
 */
function install_workflow_branches(array $settings): string {
  return 'Set to ' . join_list(process_workflow_branches($settings['branches']));
}

/**
 * Remove the example scripts and the installer, and the unused CSpell words.
 *
 * @param array $settings
 *   The settings that 'install_settings()' builds.
 *
 * @return string
 *   What was removed, or an empty string for nothing.
 */
function install_cleanup(array $settings): string {
  $removed = [];

  // Remove the sample lifecycle hooks. They demonstrate the naming convention
  // and print a marker line, so they carry no project behaviour. The 'scripts'
  // directory itself stays as the home for project-local hooks.
  if ($settings['remove_examples']) {
    @unlink('scripts/assemble-example.sh');
    @unlink('scripts/provision-example.sh');
    @unlink('scripts/start-example.sh');
    @unlink('scripts/stop-example.sh');
    $removed[] = 'the example scripts';
  }

  if ($settings['remove_self']) {
    // @codeCoverageIgnoreStart
    remove_installer(__FILE__);
    $removed[] = 'this installer';
    // @codeCoverageIgnoreEnd
  }

  return $removed === [] ? '' : 'Removed ' . join_list($removed);
}

/**
 * Remove the running installer and the directories it leaves empty.
 *
 * Windows keeps the name of an open file until the process ends, so an
 * installer inside the project moves to the project root before it is
 * removed, and its directories can go at once.
 *
 * @param string $installer
 *   The path of the installer.
 */
function remove_installer(string $installer): void {
  $root = realpath((string) getcwd());
  $path = realpath($installer);

  if ($root === FALSE || $path === FALSE) {
    return;
  }

  $dir = dirname($path);

  if ($dir === $root || !is_path_within($path, $root)) {
    @unlink($path);

    return;
  }

  $moved = $root . DIRECTORY_SEPARATOR . '.eddy-installer-' . getmypid() . '.php';

  if (!@rename($path, $moved)) {
    // @codeCoverageIgnoreStart
    $moved = $path;
    // @codeCoverageIgnoreEnd
  }

  @unlink($moved);

  while ($dir !== $root && is_path_within($dir, $root) && @rmdir($dir)) {
    $dir = dirname($dir);
  }
}

/**
 * List the extension types other than the given one.
 *
 * @param string $extension_type
 *   The extension type.
 *
 * @return array<int, string>
 *   The other extension types.
 */
function extension_types_remove(string $extension_type): array {
  return array_values(array_diff(array_keys(extension_type_specs()), [$extension_type]));
}

/**
 * Render the text that follows from the targeted Drupal majors.
 *
 * The template names every supported major in the 'core_version_requirement'
 * of the extension, and its README shows a badge for every PHP version they
 * support. Each is replaced with the same text for the selected majors.
 *
 * @param array<string> $majors
 *   The selected Drupal majors.
 */
function process_drupal_version_text(array $majors): void {
  $supported = array_map(strval(...), array_keys(drupal_version_options()));

  replace_string_content(core_version_requirement($supported), core_version_requirement($majors));
  replace_string_content(php_badges($supported), php_badges($majors));
}

/**
 * Remove deselected Drupal majors from the project.
 *
 * Removing a major strips its '#;< DRUPAL_<major> ... #;> DRUPAL_<major>'
 * blocks from every project file. Markers for kept majors are stripped later
 * by 'remove_special_comments()'.
 *
 * @param array<string> $majors
 *   The Drupal majors to remove.
 */
function remove_drupal_versions(array $majors): void {
  foreach ($majors as $major) {
    remove_tokens_with_content('DRUPAL_' . $major);
  }
}

/**
 * Remove the unselected extension types from the project.
 *
 * Removing a type strips its '#;< EXTENSION_<TYPE> ... #;> EXTENSION_<TYPE>'
 * blocks from every project file. Markers for the kept type are stripped later
 * by 'remove_special_comments()'.
 *
 * It also removes the type's files listed in 'extension_type_specs()', with
 * each directory that the removal leaves empty.
 *
 * @param array<string> $types
 *   The extension types to remove.
 */
function remove_extension_types(array $types): void {
  $specs = extension_type_specs();

  foreach ($types as $type) {
    remove_tokens_with_content('EXTENSION_' . strtoupper($type));

    foreach ($specs[$type]['files'] ?? [] as $file) {
      remove_file($file);
    }
  }
}

/**
 * Render the text that names the selected command wrappers.
 *
 * The template names both wrappers in phrases such as "`make build` or
 * `ahoy build`". Each is replaced with the same phrase for the selected
 * wrappers. Without a wrapper, these phrases sit in 'DEV_COMMAND_WRAPPER'
 * blocks instead, so only the 'AGENTS.md' note on what runs the tooling
 * installer changes.
 *
 * The Ahoy prerequisite in 'CONTRIBUTING.md' is optional only next to `make`,
 * so it loses that note when `make` is not kept.
 *
 * @param array<string> $command_wrapper
 *   The selected command wrappers.
 */
function process_command_wrapper_text(array $command_wrapper): void {
  if ($command_wrapper === []) {
    replace_string_content('The command wrappers and CI run it', 'CI runs it');

    return;
  }

  $wrappers = array_keys(command_wrapper_binaries());

  foreach (['', 'build', 'eject <file>', 'info', 'lint', 'test'] as $command) {
    replace_string_content(command_wrapper_text($wrappers, $command), command_wrapper_text($command_wrapper, $command));
  }

  if (!in_array('makefile', $command_wrapper, TRUE)) {
    replace_string_content(', optional, as an alternative to `make`', '');
  }
}

/**
 * Render the text that follows the extension type.
 *
 * The template names the directories of both extension types in the docs,
 * where no marker block fits. Each mention is replaced with the directory of
 * the extension's type.
 *
 * The FunctionalJavascript base class enables the extension as a module, with
 * Stark as the default theme. A theme cannot be enabled as a module, so its
 * base class installs it as the default theme instead.
 *
 * @param string $extension_type
 *   The extension type: 'module' or 'theme'.
 */
function process_extension_type_text(string $extension_type): void {
  $dir = $extension_type === 'theme' ? 'themes' : 'modules';

  replace_string_content(' (`web/themes/custom/` for a theme)', '');
  replace_string_content('`build/web/modules/custom/` (module) or `build/web/themes/custom/` (theme)', '`build/web/' . $dir . '/custom/`');
  replace_string_content('web/modules/custom/your_extension/tests/', 'web/' . $dir . '/custom/your_extension/tests/');

  if ($extension_type === 'theme') {
    $module_setup = implode("\n", [
      "  protected \$defaultTheme = 'stark';",
      '',
      '  /**',
      '   * {@inheritdoc}',
      '   */',
      "  protected static \$modules = ['your_extension'];",
    ]);

    replace_string_content($module_setup, "  protected \$defaultTheme = 'your_extension';");
  }
}

/**
 * Render the 'core_version_requirement' of an extension.
 *
 * @param array<int|string> $majors
 *   The Drupal majors, in any order.
 *
 * @return string
 *   The line, such as 'core_version_requirement: ^11.4 || ^12'.
 */
function core_version_requirement(array $majors): string {
  $known = drupal_version_constraints();
  $constraints = array_map(static fn(string $major): string => $known[(int) $major] ?? '^' . $major, sort_drupal_majors($majors));

  return 'core_version_requirement: ' . implode(' || ', $constraints);
}

/**
 * Render the image that the dev container of a project starts.
 *
 * The name holds the lowest PHP version that the Drupal majors support, which
 * the 'test-php-min-*' jobs of '.github/workflows/test.yml' run, so Renovate
 * never moves a project to another PHP version.
 *
 * @param array<int|string> $majors
 *   The Drupal majors, in any order.
 * @param string $tag
 *   The image tag, such as '5.3.0'.
 *
 * @return string
 *   The image, such as 'ghcr.io/drevops/eddy-devcontainer-php8.3:5.3.0'.
 */
function devcontainer_image(array $majors, string $tag): string {
  $php_versions = drupal_version_php_versions();
  $versions = [];

  foreach ($majors as $major) {
    $versions[] = $php_versions[(int) $major][0] ?? NULL;
  }

  $versions = sort_php_versions(array_values(array_filter($versions, is_string(...))));

  return 'ghcr.io/drevops/eddy-devcontainer-php' . ($versions[0] ?? '') . ':' . $tag;
}

/**
 * Render the README badges of the PHP versions that Drupal majors support.
 *
 * @param array<int|string> $majors
 *   The Drupal majors, in any order.
 *
 * @return string
 *   The badge lines, 1 per PHP version in ascending order, or an empty string
 *   for no majors.
 */
function php_badges(array $majors): string {
  $php_versions = drupal_version_php_versions();
  $versions = [];

  foreach ($majors as $major) {
    $versions = array_merge($versions, $php_versions[(int) $major] ?? []);
  }

  $badges = array_map(static fn(string $version): string => '![PHP ' . $version . '](https://img.shields.io/badge/PHP-' . $version . '-777BB4.svg)', sort_php_versions($versions));

  return implode("\n", $badges);
}

/**
 * Sort Drupal majors in numeric order and drop duplicates.
 *
 * @param array<int|string> $majors
 *   The Drupal majors.
 *
 * @return list<string>
 *   The sorted majors.
 */
function sort_drupal_majors(array $majors): array {
  $majors = array_unique(array_map(intval(...), $majors));
  sort($majors);

  return array_map(strval(...), $majors);
}

/**
 * Sort PHP versions in ascending order and drop duplicates.
 *
 * @param array<string> $versions
 *   The PHP versions, such as '8.3'.
 *
 * @return list<string>
 *   The sorted versions.
 */
function sort_php_versions(array $versions): array {
  $versions = array_unique($versions);
  sort($versions, SORT_NATURAL);

  return $versions;
}

/**
 * Map each command wrapper to the binary that runs it.
 *
 * @return array<string, string>
 *   The binaries, keyed by wrapper, in the order the template names them.
 */
function command_wrapper_binaries(): array {
  return [
    'makefile' => 'make',
    'ahoy' => 'ahoy',
  ];
}

/**
 * Render a command for each of the given command wrappers.
 *
 * @param array<string> $command_wrapper
 *   The command wrappers.
 * @param string $command
 *   The command, or an empty string for the binaries alone.
 *
 * @return string
 *   The commands, such as "`make build` or `ahoy build`".
 */
function command_wrapper_text(array $command_wrapper, string $command = ''): string {
  $commands = [];

  foreach (command_wrapper_binaries() as $wrapper => $binary) {
    if (in_array($wrapper, $command_wrapper, TRUE)) {
      $commands[] = '`' . ($command === '' ? $binary : $binary . ' ' . $command) . '`';
    }
  }

  return join_list($commands, 'or');
}

/**
 * Join items into a list for a sentence, such as 'A, B and C'.
 *
 * @param array<string> $items
 *   The items.
 * @param string $conjunction
 *   The word before the last item.
 *
 * @return string
 *   The list, or an empty string for no items.
 */
function join_list(array $items, string $conjunction = 'and'): string {
  $items = array_values($items);
  $last = array_pop($items);

  if ($last === NULL) {
    return '';
  }

  if ($items === []) {
    return $last;
  }

  return implode(', ', $items) . ' ' . $conjunction . ' ' . $last;
}

/**
 * Trim wrapper-specific permissions from Claude settings to match selection.
 *
 * @param array<string> $command_wrapper
 *   The selected command wrappers ('ahoy', 'makefile', or both).
 */
function trim_claude_settings_permissions(array $command_wrapper): void {
  filter_claude_settings_permissions(static function (mixed $permission) use ($command_wrapper): bool {
    // A settings file of an earlier install allows each wrapper as a whole,
    // such as 'Bash(make:*)'.
    $wrapper = match (TRUE) {
      is_string($permission) && preg_match('/^Bash\(ahoy[ :]/', $permission) === 1 => 'ahoy',
      is_string($permission) && preg_match('/^Bash\(make[ :]/', $permission) === 1 => 'makefile',
      default => NULL,
    };

    return $wrapper === NULL || in_array($wrapper, $command_wrapper, TRUE);
  });
}

/**
 * Remove the Claude permissions for wrapper commands that no longer exist.
 *
 * @param array<string> $commands
 *   The names of the removed 'ahoy' and 'make' commands, such as 'lint-sdc'.
 */
function remove_claude_settings_commands(array $commands): void {
  if ($commands === []) {
    return;
  }

  filter_claude_settings_permissions(static function (mixed $permission) use ($commands): bool {
    // Matches 'Bash(ahoy lint-sdc)' and a prefix rule such as
    // 'Bash(make lint-sdc:*)'.
    if (!is_string($permission) || preg_match('/^Bash\((?:ahoy|make) ([^\s:)]+)/', $permission, $matches) !== 1) {
      return TRUE;
    }

    return !in_array($matches[1], $commands, TRUE);
  });
}

/**
 * Keep the Claude permissions that a filter accepts.
 *
 * @param \Closure(mixed): bool $keep
 *   Returns whether to keep a permission of the 'allow' list.
 */
function filter_claude_settings_permissions(\Closure $keep): void {
  $file = '.claude/settings.json';

  if (!file_exists($file)) {
    return;
  }

  $raw = file_get_contents($file);

  if ($raw === FALSE) {
    // @codeCoverageIgnoreStart
    return;
    // @codeCoverageIgnoreEnd
  }

  $config = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);

  if (!is_array($config) || !isset($config['permissions']) || !is_array($config['permissions']) || !isset($config['permissions']['allow']) || !is_array($config['permissions']['allow'])) {
    throw new \RuntimeException('Invalid .claude/settings.json structure.');
  }

  $config['permissions']['allow'] = array_values(array_filter($config['permissions']['allow'], $keep));

  $encoded = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

  if (file_put_contents($file, $encoded . "\n") === FALSE) {
    // @codeCoverageIgnoreStart
    throw new \RuntimeException('Unable to write .claude/settings.json.');
    // @codeCoverageIgnoreEnd
  }
}

/**
 * Process the README and CONTRIBUTING files and download placeholder logo.
 *
 * @param string $extension_name
 *   The human-readable extension name.
 */
function process_readme(string $extension_name): void {
  @rename('README.dist.md', 'README.md');
  @rename('CONTRIBUTING.dist.md', 'CONTRIBUTING.md');

  $url = 'https://placehold.jp/000000/ffffff/200x200.png?text=' . str_replace(' ', '+', $extension_name) . '&css=%7B%22border-radius%22%3A%22%20100px%22%7D';
  $logo = @file_get_contents($url);

  if ($logo !== FALSE && $logo !== '') {
    file_put_contents('logo.png', $logo);
  }
}

/**
 * Process internal replacements, renames, and cleanups.
 *
 * @param string $extension_name
 *   The human-readable extension name.
 * @param string $extension_machine_name
 *   The machine name of the extension.
 * @param string $extension_type
 *   The extension type (module or theme).
 * @param string|null $repository
 *   The GitHub repository the README badges name, as 'owner/name', or NULL
 *   to name the machine name for both parts.
 * @param string|null $keep
 *   A file inside the template-only paths to keep, such as a kept installer,
 *   or NULL to remove them whole.
 */
function process_internal(string $extension_name, string $extension_machine_name, string $extension_type, ?string $repository = NULL, ?string $keep = NULL): void {
  $extension_machine_name_class = convert_string($extension_machine_name, 'class_name');

  // Protect the attribution link from bulk replacements.
  $attribution_link = '[Eddy](https://github.com/drevops/eddy)';
  $attribution_link_token = '__ATTRIBUTION_LINK__';
  replace_string_content($attribution_link, $attribution_link_token);

  // A repository can hold a placeholder, such as the owner 'alexskrypnyk',
  // so it goes in after the bulk replacements.
  $repository_token = '__GITHUB_REPOSITORY__';

  if ($repository !== NULL) {
    replace_string_content('YourNamespace/your_extension', $repository_token);
  }

  replace_string_content('YourNamespace', $extension_machine_name);
  replace_string_content('yournamespace', $extension_machine_name);
  replace_string_content('alexskrypnyk', $extension_machine_name);
  replace_string_content('yourproject', $extension_machine_name);
  replace_string_content('Yourproject logo', $extension_name . ' logo');
  replace_string_content('Your Extension', $extension_name);
  replace_string_content('your extension', $extension_name);
  replace_string_content('Your+Extension', $extension_machine_name);
  replace_string_content('your_extension', $extension_machine_name);
  replace_string_content('your-extension', $extension_machine_name);
  replace_string_content('YourExtension', $extension_machine_name_class);
  replace_string_content('yourExtension', lcfirst($extension_machine_name_class));
  replace_string_content('Provides your_extension functionality.', 'Provides ' . $extension_machine_name . ' functionality.');
  replace_string_content('drupal-module', 'drupal-' . $extension_type);
  replace_string_content('Drupal module scaffold FE example used for template testing.', 'Provides ' . $extension_machine_name . ' functionality.');
  replace_string_content('Drupal extension scaffold', $extension_name);
  replace_string_content('type: module', 'type: ' . $extension_type);
  replace_string_content('is a Drupal module.', 'is a Drupal ' . $extension_type . '.');
  replace_string_content('[EXTENSION_NAME]', $extension_machine_name);

  // Restore the attribution link.
  replace_string_content($attribution_link_token, $attribution_link);

  if ($repository !== NULL) {
    replace_string_content($repository_token, $repository);
  }

  remove_string_content('# Uncomment the lines below in your project.');
  uncomment_line('.gitattributes', 'AGENTS.md');
  uncomment_line('.gitattributes', 'CLAUDE.md');
  uncomment_line('.gitattributes', '.claude');
  uncomment_line('.gitattributes', '.ahoy.yml');
  uncomment_line('.gitattributes', '.cspell-project-words.txt');
  uncomment_line('.gitattributes', '.cspell.json');
  uncomment_line('.gitattributes', '.devcontainer');
  uncomment_line('.gitattributes', '.editorconfig');
  uncomment_line('.gitattributes', '.gitattributes');
  uncomment_line('.gitattributes', '.github');
  uncomment_line('.gitattributes', '.gitignore');
  uncomment_line('.gitattributes', '.npmrc');
  uncomment_line('.gitattributes', '.prettierignore');
  uncomment_line('.gitattributes', '.prettierrc.json');
  uncomment_line('.gitattributes', '.skip_npm_build');
  uncomment_line('.gitattributes', '.stylelintrc.js');
  uncomment_line('.gitattributes', '.twig-cs-fixer.php');
  uncomment_line('.gitattributes', '/LICENSE');
  uncomment_line('.gitattributes', 'Makefile');
  uncomment_line('.gitattributes', 'THREAT-MODEL.md');
  uncomment_line('.gitattributes', 'composer.dev.json');
  uncomment_line('.gitattributes', 'eslint.config.mjs');
  uncomment_line('.gitattributes', 'jest.config.js');
  uncomment_line('.gitattributes', 'patches');
  uncomment_line('.gitattributes', 'package-lock.json');
  uncomment_line('.gitattributes', 'package.json');
  uncomment_line('.gitattributes', 'phpcs.xml');
  uncomment_line('.gitattributes', 'phpstan-baseline.neon');
  uncomment_line('.gitattributes', 'phpstan.neon');
  uncomment_line('.gitattributes', 'phpunit.xml');
  uncomment_line('.gitattributes', 'rector.php');
  uncomment_line('.gitattributes', 'renovate.json');
  uncomment_line('.gitattributes', 'scripts');
  uncomment_line('.gitattributes', 'tests');

  // Rename extension files.
  @rename('your_extension.info.yml', $extension_machine_name . '.info.yml');
  @rename('your_extension.install', $extension_machine_name . '.install');
  @rename('your_extension.links.menu.yml', $extension_machine_name . '.links.menu.yml');
  @rename('your_extension.module', $extension_machine_name . '.module');
  @rename('your_extension.routing.yml', $extension_machine_name . '.routing.yml');
  @rename('your_extension.services.yml', $extension_machine_name . '.services.yml');
  @rename('your_extension.theme', $extension_machine_name . '.theme');
  @rename('config/schema/your_extension.schema.yml', 'config/schema/' . $extension_machine_name . '.schema.yml');
  @rename('src/Form/YourExtensionForm.php', 'src/Form/' . $extension_machine_name_class . 'Form.php');
  @rename('src/YourExtensionService.php', 'src/' . $extension_machine_name_class . 'Service.php');
  @rename('tests/src/Unit/YourExtensionServiceUnitTest.php', 'tests/src/Unit/' . $extension_machine_name_class . 'ServiceUnitTest.php');
  @rename('tests/src/Unit/YourExtensionPreprocessUnitTest.php', 'tests/src/Unit/' . $extension_machine_name_class . 'PreprocessUnitTest.php');
  @rename('tests/src/Kernel/YourExtensionFormKernelTest.php', 'tests/src/Kernel/' . $extension_machine_name_class . 'FormKernelTest.php');
  @rename('tests/src/Kernel/YourExtensionHooksKernelTest.php', 'tests/src/Kernel/' . $extension_machine_name_class . 'HooksKernelTest.php');
  @rename('tests/src/Kernel/YourExtensionServiceKernelTest.php', 'tests/src/Kernel/' . $extension_machine_name_class . 'ServiceKernelTest.php');
  @rename('tests/src/Functional/YourExtensionFunctionalTest.php', 'tests/src/Functional/' . $extension_machine_name_class . 'FunctionalTest.php');
  @rename('tests/src/FunctionalJavascript/YourExtensionFunctionalJavascriptTestBase.php', 'tests/src/FunctionalJavascript/' . $extension_machine_name_class . 'FunctionalJavascriptTestBase.php');
  @rename('tests/src/FunctionalJavascript/YourExtensionSmokeFunctionalJavascriptTest.php', 'tests/src/FunctionalJavascript/' . $extension_machine_name_class . 'SmokeFunctionalJavascriptTest.php');
  @rename('css/your_extension.css', 'css/' . $extension_machine_name . '.css');
  @rename('js/your_extension.js', 'js/' . $extension_machine_name . '.js');
  @rename('js/your_extension.test.js', 'js/' . $extension_machine_name . '.test.js');
  @rename('your_extension.libraries.yml', $extension_machine_name . '.libraries.yml');

  foreach (scaffold_paths() as $pattern) {
    foreach (glob($pattern) ?: [] as $path) {
      is_dir($path) ? remove_dir($path, $keep) : @unlink($path);
    }
  }

  remove_tokens_with_content('META');
  remove_special_comments();

  // The template's own copies are scaffold paths, which the marker passes
  // skip, so the project's copies take their names only after the removal
  // and the marker passes above.
  @rename('RELEASING.dist.md', 'RELEASING.md');
  @rename('SECURITY.dist.md', 'SECURITY.md');

  remove_renovate_eddy_managers();
}

/**
 * Remove the Renovate managers that update only the template's own files.
 *
 * The 'dockerfile' manager updates the stages of the dev container image in
 * '.eddy/devcontainer/', which a generated project doesn't have. The regex
 * custom managers keep only what reads a file of the project.
 */
function remove_renovate_eddy_managers(): void {
  remove_renovate_manager('dockerfile');
  scope_renovate_regex_managers();
}

/**
 * Keep the parts of the regex custom managers that read a file of the project.
 *
 * Each regex entry of 'customManagers' keeps the match strings that match a
 * project file of its file patterns, and the file patterns of the files those
 * match strings match. An entry left without a file pattern goes. A
 * 'custom.regex' package rule loses the manager when no entry left reads any
 * of its 'matchDepNames'. With no regex entry left, the 'custom.regex'
 * manager goes through 'remove_renovate_manager()'.
 *
 * Each list of scalars stays on 1 line, as the template writes it.
 */
function scope_renovate_regex_managers(): void {
  $file = 'renovate.json';
  $config = read_json_file($file);

  if ($config === NULL) {
    return;
  }

  $root = (string) getcwd();
  $paths = array_map(static fn(string $path): string => substr($path, strlen($root) + 1), get_files());
  $custom_managers = [];
  $dep_names = [];

  foreach ((array) ($config['customManagers'] ?? []) as $custom) {
    if (!is_array($custom) || ($custom['customType'] ?? NULL) !== 'regex') {
      $custom_managers[] = $custom;

      continue;
    }

    $pattern_paths = [];
    $contents = [];

    foreach ((array) ($custom['managerFilePatterns'] ?? []) as $pattern) {
      $matched = is_string($pattern) ? array_values(array_filter($paths, static fn(string $path): bool => renovate_file_pattern_matches($pattern, $path))) : [];

      if ($matched === []) {
        continue;
      }

      $pattern_paths[] = [$pattern, $matched];

      foreach ($matched as $path) {
        $contents[$path] = (string) file_get_contents($path);
      }
    }

    $match_strings = [];
    $read_paths = [];

    foreach ((array) ($custom['matchStrings'] ?? []) as $match_string) {
      if (!is_string($match_string)) {
        continue;
      }

      $read = FALSE;

      foreach ($contents as $path => $content) {
        $matched_dep_names = renovate_match_string_dep_names($match_string, [$path => $content]);

        if ($matched_dep_names === NULL) {
          continue;
        }

        $read = TRUE;
        $read_paths[] = $path;
        $dep_names = array_merge($dep_names, $matched_dep_names);
      }

      if ($read) {
        $match_strings[] = $match_string;
      }
    }

    // A pattern stays only when a match string reads 1 of its files.
    $patterns = array_column(array_filter($pattern_paths, static fn(array $item): bool => array_intersect($item[1], $read_paths) !== []), 0);

    if ($patterns === []) {
      continue;
    }

    if (is_string($custom['depNameTemplate'] ?? NULL)) {
      $dep_names[] = $custom['depNameTemplate'];
    }

    $custom['managerFilePatterns'] = $patterns;
    $custom['matchStrings'] = $match_strings;
    $custom_managers[] = $custom;
  }

  $regex_managers = array_filter($custom_managers, static fn(mixed $custom): bool => is_array($custom) && ($custom['customType'] ?? NULL) === 'regex');

  if ($regex_managers === []) {
    remove_renovate_manager('custom.regex');

    return;
  }

  $updated = $config;
  $updated['customManagers'] = $custom_managers;

  if (is_array($updated['packageRules'] ?? NULL)) {
    $rules = [];

    foreach ($updated['packageRules'] as $rule) {
      if (is_array($rule) && is_array($rule['matchManagers'] ?? NULL) && in_array('custom.regex', $rule['matchManagers'], TRUE) && is_array($rule['matchDepNames'] ?? NULL) && array_intersect(array_filter($rule['matchDepNames'], is_string(...)), $dep_names) === []) {
        $rule['matchManagers'] = array_values(array_filter($rule['matchManagers'], static fn(mixed $manager): bool => $manager !== 'custom.regex'));

        if ($rule['matchManagers'] === []) {
          continue;
        }
      }

      $rules[] = $rule;
    }

    $updated['packageRules'] = $rules;
  }

  if ($updated === $config) {
    return;
  }

  write_json_file($file, $updated, inline_lists: TRUE);
}

/**
 * Check whether a Renovate 'managerFilePatterns' entry matches a path.
 *
 * Renovate reads an entry between slashes, such as '/^audit\.yml$/', as a
 * regular expression and any other entry as a glob, where '**' crosses
 * directories and '*' and '?' don't.
 *
 * @param string $pattern
 *   The entry.
 * @param string $path
 *   The path, relative to the project root.
 *
 * @return bool
 *   Whether the entry matches the path.
 */
function renovate_file_pattern_matches(string $pattern, string $path): bool {
  if (preg_match('#^/(.+)/([a-z]*)$#s', $pattern, $matches) !== 1) {
    $glob = strtr(preg_quote($pattern, '#'), ['\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*', '\?' => '[^/]']);

    return preg_match('#^' . $glob . '$#', $path) === 1;
  }

  // PCRE has no 'g' flag and the other JavaScript flags have no counterpart.
  $flags = (string) preg_replace('/[^imsu]/', '', $matches[2]);

  return @preg_match('#' . str_replace('#', '\#', $matches[1]) . '#' . $flags, $path) === 1;
}

/**
 * Read the dependencies that a Renovate regex match string finds.
 *
 * @param string $match_string
 *   The regular expression, without delimiters.
 * @param array<string, string> $contents
 *   The content of each file to search, keyed by path.
 *
 * @return list<string>|null
 *   The 'depName' captures, or NULL when the match string matches no file.
 */
function renovate_match_string_dep_names(string $match_string, array $contents): ?array {
  $regex = '~' . str_replace('~', '\~', $match_string) . '~';
  $found = FALSE;
  $dep_names = [];

  foreach ($contents as $content) {
    if (!@preg_match_all($regex, $content, $matches)) {
      continue;
    }

    $found = TRUE;
    $dep_names = array_merge($dep_names, array_values(array_filter($matches['depName'] ?? [], static fn(string $name): bool => $name !== '')));
  }

  return $found ? $dep_names : NULL;
}

/**
 * Set the branches that the shipped workflows run on.
 *
 * The template's workflows filter on 'main', the template's own branch. They
 * take the given branches instead. Without any, they take the 'push' branches
 * of the committed 'test.yml', or the defaults of
 * 'default_workflow_branches()' when 'HEAD' holds no project copy of it.
 *
 * @param array<int, string> $branches
 *   The branches, unquoted, or an empty array to read them from the committed
 *   workflow.
 *
 * @return array<int, string>
 *   The branches the workflows run on.
 */
function process_workflow_branches(array $branches): array {
  $branches = $branches ?: committed_workflow_branches('.github/workflows/test.yml') ?: default_workflow_branches();

  set_workflow_branches('.github/workflows/test.yml', $branches);
  set_workflow_branches('.github/workflows/draft-release-notes.yml', $branches);
  set_workflow_branches('.github/workflows/audit.yml', $branches);

  return $branches;
}

/**
 * List the branches of the workflows of a new project.
 *
 * 'WORKFLOW_MAJOR_BRANCHES' matches every major branch, including one created
 * after the install. The default branch of 'origin' and the current branch go
 * first by name when it doesn't match them, such as 'main'. So pushes to the
 * default branch and the first push of the project run the workflows.
 *
 * @return non-empty-array<int, string>
 *   The branches, unquoted.
 */
function default_workflow_branches(): array {
  $names = array_filter([origin_default_branch(), current_git_branch()], static fn(?string $branch): bool => $branch !== NULL && !workflow_branches_match([WORKFLOW_MAJOR_BRANCHES], $branch));

  return [...array_map(workflow_glob_escape(...), array_values(array_unique($names))), WORKFLOW_MAJOR_BRANCHES];
}

/**
 * Escape a branch name for a branch filter of a workflow trigger.
 *
 * Git allows '+', '!' and '\' in a branch name, which GitHub reads as
 * filter operators.
 *
 * @param string $branch
 *   The branch name.
 *
 * @return string
 *   The filter pattern that matches only the branch.
 */
function workflow_glob_escape(string $branch): string {
  return (string) preg_replace('/[\\\\*?+\[\]!]/', '\\\\$0', $branch);
}

/**
 * Parse a comma-separated list of workflow branches.
 *
 * Each branch is unquoted as a YAML scalar, so '[0-9]+.x' and [0-9]+.x are
 * the same branch.
 *
 * @param string $list
 *   The list, such as '1.x,2.x' or 'main,[0-9]+.x'.
 *
 * @return array<int, string>
 *   The branches, unquoted, or an empty array when the list holds none.
 *
 * @throws \Exception
 *   When a branch holds whitespace or a control character.
 */
function parse_branch_list(string $list): array {
  $branches = array_values(array_filter(array_map(workflow_scalar(...), explode(',', $list)), static fn(string $branch): bool => $branch !== ''));

  foreach ($branches as $branch) {
    // Each branch is written as 1 line of a YAML sequence.
    if (preg_match('/[\s[:cntrl:]]/', $branch) === 1) {
      throw new \Exception(sprintf('Invalid branch: "%s". Separate branches with commas.', $branch));
    }
  }

  return $branches;
}

/**
 * Read the 'push' branches of the committed copy of a workflow.
 *
 * A copy that still holds '#;' markers is the template's own, not a project's.
 *
 * @param string $file
 *   The workflow path, relative to the current directory.
 *
 * @return array<int, string>
 *   The branches, unquoted, or an empty array when the current directory has
 *   no commit that holds a project copy of the workflow.
 */
function committed_workflow_branches(string $file): array {
  $output = [];
  $exit_code = 0;
  // './' resolves the path against the current directory rather than the
  // repository root.
  exec(sprintf('git show %s 2>%s', escapeshellarg('HEAD:./' . $file), null_device()), $output, $exit_code);

  if ($exit_code !== 0) {
    return [];
  }

  $content = implode("\n", $output);

  if (str_contains($content, '#;')) {
    return [];
  }

  return array_values(array_filter(array_map(workflow_scalar(...), workflow_push_branches($content)), static fn(string $branch): bool => $branch !== ''));
}

/**
 * Read the branches that the 'push' trigger of a workflow filters on.
 *
 * @param string $content
 *   The workflow YAML.
 *
 * @return array<int, string>
 *   The branches, as 'workflow_event_branches()' reads them.
 */
function workflow_push_branches(string $content): array {
  return workflow_event_branches($content, 'push');
}

/**
 * Read the branches that a trigger of a workflow filters on.
 *
 * Reads a block or a single-line flow sequence under 'on.<event>.<filter>'
 * and keeps each branch as written, quotes included.
 *
 * @param string $content
 *   The workflow YAML.
 * @param string $event
 *   The trigger, such as 'push' or 'pull_request'.
 * @param string $filter
 *   The filter key: 'branches' or 'branches-ignore'.
 *
 * @return array<int, string>
 *   The branches, or an empty array when the trigger has no such filter.
 */
function workflow_event_branches(string $content, string $event, string $filter = 'branches'): array {
  $branches = [];
  $keys = [];
  $list_indent = NULL;

  foreach (explode("\n", $content) as $line) {
    // YAML opens a comment only at a '#' that starts the line or follows
    // whitespace.
    $line = rtrim(preg_replace('/(^|\s)#.*$/', '', $line) ?? $line);
    $text = ltrim($line);

    if ($text === '') {
      continue;
    }

    $indent = strlen($line) - strlen($text);

    // YAML allows the items of a sequence at the indentation of its key.
    if ($list_indent !== NULL && $indent >= $list_indent && str_starts_with($text, '-')) {
      $branches[] = trim(substr($text, 1));

      continue;
    }

    $list_indent = NULL;

    // $keys maps the indentation of each enclosing key to its name.
    $keys = array_filter($keys, static fn(int $key_indent): bool => $key_indent < $indent, ARRAY_FILTER_USE_KEY);

    if (preg_match('/^([\'"]?)([\w-]+)\1:\s*(.*)$/', $text, $matches) !== 1) {
      continue;
    }

    [, , $key, $value] = $matches;

    if ($key === $filter && array_values($keys) === ['on', $event]) {
      if ($value === '') {
        $list_indent = $indent;
      }
      elseif (preg_match('/^\[(.*)\]$/', $value, $flow) === 1) {
        $branches = array_values(array_filter(array_map(trim(...), explode(',', $flow[1])), static fn(string $branch): bool => $branch !== ''));
      }
    }

    $keys[$indent] = $key;
  }

  return $branches;
}

/**
 * Replace the 'main' branch filters of a workflow.
 *
 * Each branch is written single-quoted, because YAML reads a leading '[' of
 * an unquoted pattern such as '[0-9]+.x' as a sequence, and a leading '*' as
 * an alias.
 *
 * @param string $file
 *   The workflow path.
 * @param non-empty-array<int, string> $branches
 *   The branches to filter on instead, unquoted.
 */
function set_workflow_branches(string $file, array $branches): void {
  if (!file_exists($file)) {
    return;
  }

  $content = file_get_contents($file);

  if ($content === FALSE) {
    // @codeCoverageIgnoreStart
    return;
    // @codeCoverageIgnoreEnd
  }

  // Each replacement line keeps the indentation and the line ending of the
  // line it replaces.
  $content = preg_replace_callback('/^( +)- main(\r?)$/m', static function (array $matches) use ($branches): string {
    $lines = array_map(static fn(string $branch): string => $matches[1] . "- '" . str_replace("'", "''", $branch) . "'" . $matches[2], $branches);

    return implode("\n", $lines);
  }, $content) ?? $content;

  file_put_contents($file, $content);
}

/**
 * Parse the GitHub repository of the project.
 *
 * @param string $value
 *   The repository as 'owner/name', such as 'drevops/eddy', or an empty
 *   string.
 *
 * @return string|null
 *   The repository, or NULL when the value is empty.
 *
 * @throws \Exception
 *   When the value is not an 'owner/name' pair.
 */
function parse_github_repository(string $value): ?string {
  $value = trim($value);

  if ($value === '') {
    return NULL;
  }

  if (preg_match('#^[A-Za-z0-9][A-Za-z0-9-]*/[A-Za-z0-9._-]+$#', $value) !== 1 || in_array(basename($value), ['.', '..'], TRUE)) {
    throw new \Exception(sprintf('Invalid GitHub repository: "%s". Use the owner/name form, such as drevops/eddy.', $value));
  }

  return $value;
}

/**
 * Read the GitHub repository from a git remote URL.
 *
 * @param string $url
 *   The URL, such as 'git@github.com:drevops/eddy.git' or
 *   'https://github.com/drevops/eddy'.
 *
 * @return string|null
 *   The repository as 'owner/name', or NULL when the URL does not point to a
 *   repository on GitHub.
 */
function github_repository_from_url(string $url): ?string {
  if (preg_match('#^(?:[a-z][a-z0-9+.-]*://)?(?:[^@/]+@)?github\.com[:/]([A-Za-z0-9][A-Za-z0-9-]*)/([A-Za-z0-9._-]+?)(?:\.git)?/?$#', trim($url), $matches) !== 1) {
    return NULL;
  }

  return $matches[1] . '/' . $matches[2];
}

/**
 * Read the GitHub repository from the 'origin' remote.
 *
 * Only a repository whose root is the current directory counts: a copy of
 * the template inside another repository is not that repository's project.
 *
 * @return string|null
 *   The repository as 'owner/name', or NULL when the current directory is not
 *   the root of a git repository with an 'origin' remote on GitHub.
 */
function origin_github_repository(): ?string {
  if (!git_root_is_cwd()) {
    return NULL;
  }

  $output = [];
  $exit_code = 0;
  exec('git remote get-url origin 2>' . null_device(), $output, $exit_code);

  return $exit_code === 0 ? github_repository_from_url($output[0] ?? '') : NULL;
}

/**
 * Read the current branch of the git repository.
 *
 * Only a repository whose root is the current directory counts, as in
 * 'origin_github_repository()'.
 *
 * @return string|null
 *   The branch, or NULL when the current directory is not the root of a git
 *   repository or its 'HEAD' is detached.
 */
function current_git_branch(): ?string {
  return git_root_is_cwd() ? git_symbolic_ref('HEAD', 'refs/heads/') : NULL;
}

/**
 * Read the default branch of the 'origin' remote.
 *
 * A clone records it as 'refs/remotes/origin/HEAD'. Only a repository whose
 * root is the current directory counts, as in 'origin_github_repository()'.
 *
 * @return string|null
 *   The branch, or NULL when the current directory is not the root of a git
 *   repository or the repository records no default branch of 'origin'.
 */
function origin_default_branch(): ?string {
  return git_root_is_cwd() ? git_symbolic_ref('refs/remotes/origin/HEAD', 'refs/remotes/origin/') : NULL;
}

/**
 * Read the name of the ref that a symbolic ref points to, under a prefix.
 *
 * The full target is read, because '--short' keeps 'heads/' on a branch that
 * shares its name with a tag.
 *
 * @param string $ref
 *   The symbolic ref, such as 'HEAD'.
 * @param string $prefix
 *   The prefix that the target must start with, such as 'refs/heads/'.
 *
 * @return string|null
 *   The target without the prefix, or NULL when the ref is missing, not
 *   symbolic or points outside the prefix.
 */
function git_symbolic_ref(string $ref, string $prefix): ?string {
  $output = [];
  $exit_code = 0;
  exec('git symbolic-ref --quiet ' . escapeshellarg($ref) . ' 2>' . null_device(), $output, $exit_code);
  $target = trim($output[0] ?? '');

  if ($exit_code !== 0 || !str_starts_with($target, $prefix) || strlen($target) === strlen($prefix)) {
    return NULL;
  }

  return substr($target, strlen($prefix));
}

/**
 * Check whether the current directory is the root of a git repository.
 *
 * @return bool
 *   Whether it is.
 */
function git_root_is_cwd(): bool {
  $output = [];
  $exit_code = 0;
  exec('git rev-parse --show-toplevel 2>' . null_device(), $output, $exit_code);
  $root = $output[0] ?? '';

  return $exit_code === 0 && $root !== '' && realpath($root) === realpath((string) getcwd());
}

/**
 * Configure the GitHub repository of an existing project.
 *
 * It runs the GitHub questions of the installer on their own and leaves the
 * project files untouched. With '--dry-run', it changes nothing on GitHub
 * and prints the plan lines of 'github_plan()' on stdout, so the questions
 * and the progress go to the progress output.
 *
 * @param array<string> $arguments
 *   The arguments after 'github'.
 * @param resource|\Closure|null $progress
 *   Where a dry run draws the questions and the progress. Defaults to STDERR.
 *
 * @return int
 *   The exit code: 0, 1 on a failure, and 2 for a dry run whose plan holds a
 *   difference.
 */
function github_command(array $arguments = [], mixed $progress = NULL): int {
  // An installer without the option would apply what it was asked to preview,
  // so an unknown argument stops the command.
  $unknown = array_values(array_diff($arguments, ['--dry-run']));

  if ($unknown !== []) {
    throw new \Exception(sprintf('The github command takes only --dry-run, not %s.', join_list($unknown)));
  }

  $dry_run = in_array('--dry-run', $arguments, TRUE);

  if (github_token() === '') {
    throw new \Exception(sprintf('Set %s to a GitHub token to configure the GitHub repository. See https://eddy.drevops.com/installation#configure-the-github-repository.', GITHUB_TOKEN_VARIABLE));
  }

  // An existing project publishes nothing unless creation is asked for.
  $flow = github_prompts(Prompty::flow(), static fn(): string => origin_github_repository() ?? github_default_repository(basename((string) getcwd())), FALSE, NULL, $dry_run);
  $lines = [];

  if ($dry_run) {
    $flow->task(
      'github_plan',
      'Reading the GitHub repository',
      static function (array $answers) use (&$lines): bool {
        $lines = github_plan(github_settings($answers));

        return TRUE;
      },
      success: static function () use (&$lines): string {
        return github_plan_holds_changes($lines) ? 'The plan holds differences' : 'The repository matches the project';
      },
    )->unnumbered();
  }
  else {
    $flow->task('github_configure', 'Configuring the GitHub repository', static fn(array $answers): array => github_configure(github_settings($answers)), success: 'Configured the GitHub repository')->unnumbered();
  }

  try {
    $results = $flow->run(
      intro: $dry_run ? 'Eddy - GitHub repository dry run' : 'Eddy - GitHub repository setup',
      outro: $dry_run ? 'Dry run complete. Nothing changed on GitHub.' : 'GitHub repository settings complete.',
      cancelled: 'Cancelled.',
      failed: 'Failed.',
      numbering: TRUE,
      env_prefix: 'INSTALL_',
      output: $dry_run ? ($progress ?? STDERR) : NULL,
      interactive: 'auto',
    );
  }
  catch (\Exception $exception) {
    if (!Prompty::isDrawn($exception)) {
      throw $exception;
    }

    return 1;
  }

  if ($results === NULL) {
    return 1;
  }

  if (!$dry_run) {
    return 0;
  }

  print implode('', array_map(static fn(string $line): string => $line . "\n", $lines));

  return github_plan_holds_changes($lines) ? 2 : 0;
}

/**
 * Add the questions of the GitHub repository setup to a flow.
 *
 * A 'No' to a parent question doesn't skip its children, so each question
 * takes the condition that decides whether the setup runs.
 *
 * @param PromptyFlow $flow
 *   The flow, with the scope the questions go into open.
 * @param \Closure $default_repository
 *   Takes the answers and returns the default repository, as 'owner/name'.
 * @param bool $create
 *   The default answer to creating a repository that doesn't exist.
 * @param \Closure|null $enabled
 *   Takes the answers and returns whether to ask the questions, or NULL to
 *   always ask them.
 * @param bool $dry_run
 *   Whether the setup is a dry run, which creates nothing and so asks
 *   nothing about creating the repository.
 *
 * @return PromptyFlow
 *   The flow.
 */
function github_prompts(PromptyFlow $flow, \Closure $default_repository, bool $create, ?\Closure $enabled = NULL, bool $dry_run = FALSE): PromptyFlow {
  $enabled ??= static fn(): bool => TRUE;
  $status = static fn(array $answers): string => $enabled($answers) ? github_repository_status((string) $answers['github_repository']) : 'ready';

  return $flow
    ->text('github_repository', 'GitHub repository', default: $default_repository, description: 'The repository to configure, as owner/name.', transform: trim(...), validate: github_repository_error(...))
    ->when($enabled)
    ->confirm(
      'github_create',
      'Create the repository',
      default: $create,
      description: static fn(array $answers): string => sprintf("%s does not exist on GitHub, holds no commits, or the token can't access it. Yes creates it when it's missing, commits the project and pushes it.", $answers['github_repository']),
    )
    ->when(static fn(array $answers): bool => !$dry_run && $status($answers) !== 'ready')
    ->children()
    ->select('github_visibility', 'Visibility', options: ['public' => 'Public', 'private' => 'Private'], default: 'public', description: 'A private repository skips secret scanning, private vulnerability reporting and the code scanning check, which need a paid plan there.')
    ->when(static fn(array $answers): bool => $status($answers) === 'missing' && $answers['github_create'] === TRUE)
    ->end()
    ->multiselect(
      'github_settings',
      'Repository settings',
      options: github_settings_options(),
      default: array_keys(github_settings_options()),
      description: 'Each setting reads the repository first and changes only what differs.',
      hints: github_settings_hints(),
    )
    ->when($enabled)
    ->confirm(
      'github_labels_prune',
      'Delete labels not in the list',
      default: FALSE,
      description: 'Removes every other label, such as the ones GitHub adds to a new repository.',
    )
    ->when(static fn(array $answers): bool => $enabled($answers) && in_array('labels', (array) $answers['github_settings'], TRUE));
}

/**
 * Define the selectable settings of the GitHub repository setup.
 *
 * @return array<string, string>
 *   Map of setting to its label, in the order they are applied.
 */
function github_settings_options(): array {
  return [
    'general' => 'General settings',
    'labels' => 'Labels',
    'security' => 'Security settings',
    'immutable_releases' => 'Immutable releases',
    'release_environment' => 'Deployment environments',
    'tag_ruleset' => 'Tag ruleset',
    'branch_ruleset' => 'Default branch ruleset with required checks',
  ];
}

/**
 * Describe what each setting of the GitHub repository setup applies.
 *
 * @return array<string, string>
 *   Map of setting to its hint.
 */
function github_settings_hints(): array {
  return [
    'general' => 'Squash and rebase merges, auto-merge, branch deletion after a merge, and no wiki, projects or discussions.',
    'labels' => '12 labels for pull request triage, such as AUTOMERGE and Needs review.',
    'security' => 'Secret scanning with push protection, Dependabot alerts, private vulnerability reporting and a read-only workflow token.',
    'immutable_releases' => 'Locks the tag and the assets of every published release.',
    'release_environment' => "Creates release, which makes each version tag wait for your approval before it deploys, and canary for branch deployments. Pull requests can't read the deploy secrets in them.",
    'tag_ruleset' => 'Lets only the maintain and admin roles create, move or delete a tag.',
    'branch_ruleset' => 'Blocks deleting and force-pushing the default branch and the major branches, such as 2.x, and requires the CI checks of your workflows.',
  ];
}

/**
 * Build the settings of the GitHub repository setup from the answers.
 *
 * @param array $answers
 *   The answers, keyed by prompt.
 *
 * @return array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool}
 *   The settings that 'github_configure()' takes.
 */
function github_settings(array $answers): array {
  return [
    'repository' => (string) $answers['github_repository'],
    // A repository that exists skips the prompt, which answers NULL.
    'create' => ($answers['github_create'] ?? NULL) === TRUE,
    // Only a repository that is missing asks for its visibility.
    'visibility' => isset($answers['github_visibility']) ? (string) $answers['github_visibility'] : NULL,
    'settings' => array_values(array_map(strval(...), (array) $answers['github_settings'])),
    'labels_prune' => ($answers['github_labels_prune'] ?? NULL) === TRUE,
  ];
}

/**
 * Read the token of the GitHub repository setup.
 *
 * Only this variable counts, so a 'GITHUB_TOKEN' exported for another tool
 * never changes a repository.
 *
 * @return string
 *   The token, or an empty string when it is not set.
 */
function github_token(): string {
  return trim((string) getenv(GITHUB_TOKEN_VARIABLE));
}

/**
 * Read the base URL of the GitHub REST API.
 *
 * @return string
 *   The URL without a trailing slash.
 */
function github_api_url(): string {
  $url = trim((string) getenv('INSTALL_GITHUB_API_URL'));

  return rtrim($url === '' ? 'https://api.github.com' : $url, '/');
}

/**
 * Read the base URL that git pushes a created repository to.
 *
 * @return string
 *   The URL without a trailing slash.
 */
function github_git_url(): string {
  $url = trim((string) getenv('INSTALL_GITHUB_URL'));

  return rtrim($url === '' ? 'https://github.com' : $url, '/');
}

/**
 * Check a GitHub repository answer.
 *
 * @param string $value
 *   The repository, as 'owner/name'.
 *
 * @return string|null
 *   The reason the value is not valid, or NULL when it is.
 */
function github_repository_error(string $value): ?string {
  if (trim($value) === '') {
    return 'GitHub repository is required.';
  }

  try {
    parse_github_repository($value);
  }
  catch (\Exception $exception) {
    return $exception->getMessage();
  }

  return NULL;
}

/**
 * Build the default repository from the login of the token.
 *
 * @param string $name
 *   The repository name.
 *
 * @return string
 *   The repository as 'login/name', or an empty string when the token can't
 *   read its login.
 */
function github_default_repository(string $name): string {
  try {
    $user = github_expect(github_request('GET', 'user'), 'Metadata: read');
  }
  catch (\Exception) {
    return '';
  }

  return is_array($user) && is_string($user['login'] ?? NULL) ? $user['login'] . '/' . $name : '';
}

/**
 * Read whether a GitHub repository is missing, empty or ready.
 *
 * The question that offers to create the repository asks this on every
 * redraw, so the answer is kept per repository.
 *
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @return string
 *   'missing' when the token can't read the repository, 'empty' when it holds
 *   no commits, or 'ready'. A failed request counts as 'ready', so the setup
 *   step reports the error.
 */
function github_repository_status(string $repository): string {
  static $status = [];

  if (!isset($status[$repository])) {
    try {
      $request = github_request(...);

      if (github_repository_state($request, $repository) === NULL) {
        $status[$repository] = 'missing';
      }
      else {
        $status[$repository] = github_repository_empty($request, $repository) ? 'empty' : 'ready';
      }
    }
    catch (\RuntimeException) {
      $status[$repository] = 'ready';
    }
  }

  return $status[$repository];
}

/**
 * Send a request to the GitHub REST API, with the setup token when one is set.
 *
 * @param string $method
 *   The HTTP method.
 * @param string $path
 *   The path below the API URL, such as 'repos/owner/name'.
 * @param array|null $body
 *   The JSON body, or NULL for none.
 *
 * @return array{status: int, body: mixed, message: string}
 *   The HTTP status, or 0 when the request failed, the decoded body and the
 *   message GitHub returned with an error.
 */
function github_request(string $method, string $path, ?array $body = NULL): array {
  $headers = [
    'Accept: application/vnd.github+json',
    'User-Agent: eddy-installer',
    'X-GitHub-Api-Version: 2022-11-28',
  ];

  // GitHub rejects an empty token, and answers public reads without one.
  if (github_token() !== '') {
    $headers[] = 'Authorization: Bearer ' . github_token();
  }

  $content = $body === NULL ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

  if ($body !== NULL) {
    $headers[] = 'Content-Type: application/json';
  }

  // GitHub rejects a PUT without a length, and the stream sends none for an
  // empty body.
  if ($method !== 'GET') {
    $headers[] = 'Content-Length: ' . strlen($content);
  }

  // The stream would send the token to any host a redirect names, so the
  // redirects are followed here, within the origin of the API URL only.
  $context = stream_context_create([
    'http' => [
      'method' => $method,
      'header' => implode("\r\n", $headers),
      'content' => $content,
      'ignore_errors' => TRUE,
      'follow_location' => 0,
      'timeout' => 30,
    ],
  ]);
  $url = github_api_url() . '/' . ltrim($path, '/');

  for ($redirects = 0; $redirects <= 3; $redirects++) {
    $stream = @fopen($url, 'r', FALSE, $context);

    if ($stream === FALSE) {
      return ['status' => 0, 'body' => NULL, 'message' => error_get_last()['message'] ?? 'the request failed'];
    }

    $response = (string) stream_get_contents($stream);
    $meta = stream_get_meta_data($stream);
    fclose($stream);

    $received = array_values(array_filter((array) ($meta['wrapper_data'] ?? []), is_string(...)));
    $location = github_redirect($received, $url);

    if ($location === NULL) {
      return github_response($received, $response);
    }

    $url = $location;
  }

  return ['status' => 0, 'body' => NULL, 'message' => 'too many redirects'];
}

/**
 * Read the redirect of a response that stays within the API origin.
 *
 * @param array<int, string> $headers
 *   The response headers.
 * @param string $url
 *   The URL that was requested.
 *
 * @return string|null
 *   The URL to request next, or NULL when the response is no redirect or
 *   points to another origin.
 */
function github_redirect(array $headers, string $url): ?string {
  $response = github_response($headers, '');

  if (!in_array($response['status'], [301, 302, 307, 308], TRUE)) {
    return NULL;
  }

  $location = NULL;

  foreach ($headers as $header) {
    if (preg_match('/^Location:\s*(\S+)/i', $header, $matches) === 1) {
      $location = $matches[1];
    }
  }

  if ($location === NULL) {
    return NULL;
  }

  $origin = static fn(string $value): string => (string) preg_replace('#^([a-z][a-z0-9+.-]*://[^/]+).*$#i', '$1', $value);

  if (str_starts_with($location, '/')) {
    $location = $origin($url) . $location;
  }

  return strcasecmp($origin($location), $origin(github_api_url())) === 0 ? $location : NULL;
}

/**
 * Parse a response of the GitHub REST API.
 *
 * @param array<int, string> $headers
 *   The response headers. A redirect adds a status line per response.
 * @param string $content
 *   The response body.
 *
 * @return array{status: int, body: mixed, message: string}
 *   The status of the last response, the decoded body and the error message.
 */
function github_response(array $headers, string $content): array {
  $status = 0;

  foreach ($headers as $header) {
    if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $matches) === 1) {
      $status = (int) $matches[1];
    }
  }

  $body = $content === '' ? NULL : json_decode($content, TRUE);
  $message = is_array($body) && is_string($body['message'] ?? NULL) ? $body['message'] : '';

  foreach (is_array($body) && is_array($body['errors'] ?? NULL) ? $body['errors'] : [] as $error) {
    $detail = is_array($error) ? ($error['message'] ?? $error['code'] ?? '') : $error;

    if (is_string($detail) && $detail !== '') {
      $message .= ': ' . $detail;
    }
  }

  return ['status' => $status, 'body' => $body, 'message' => $message];
}

/**
 * Return the body of a response with an expected status.
 *
 * @param array{status: int, body: mixed, message: string} $response
 *   The response.
 * @param string $permission
 *   The token permission the request needs, such as 'Administration: write'.
 * @param array<int> $statuses
 *   The statuses that mean success.
 *
 * @return mixed
 *   The decoded body.
 *
 * @throws \RuntimeException
 *   When the status is another one. The code is 'GITHUB_FORBIDDEN' when the
 *   token doesn't allow the request, and 'GITHUB_SKIPPED' when the plan
 *   doesn't.
 */
function github_expect(array $response, string $permission, array $statuses = [200]): mixed {
  // A dry run sends no write, so the write it answers succeeds.
  if ($response['status'] === GITHUB_DRY_RUN || in_array($response['status'], $statuses, TRUE)) {
    return $response['body'];
  }

  $message = $response['message'];

  // GitHub answers a rate limit with 403 or 429. The setting didn't run, so it
  // fails rather than counting as skipped.
  if ($response['status'] === 429 || preg_match('/rate limit/i', $message) === 1) {
    throw new \RuntimeException(trim(sprintf('rate limited (HTTP %d %s), so run the setup again later', $response['status'], $message)));
  }

  // GitHub answers a feature that the plan lacks with 403 or 422, and names
  // the plan in the message.
  if (preg_match('/upgrade to github|github pro|github team|advanced security/i', $message) === 1) {
    throw new \RuntimeException('needs a public repository or a paid plan', GITHUB_SKIPPED);
  }

  if ($response['status'] === 403) {
    throw new \RuntimeException(sprintf('token lacks %s', $permission), GITHUB_FORBIDDEN);
  }

  throw new \RuntimeException($response['status'] === 0 ? $message : trim(sprintf('HTTP %d %s', $response['status'], $message)));
}

/**
 * List the maps in a value of a decoded response.
 *
 * @param mixed $value
 *   The value, such as the list of labels.
 *
 * @return list<array<mixed>>
 *   The items that are arrays.
 */
function github_items(mixed $value): array {
  return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
}

/**
 * Read every page of a list from the GitHub REST API.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $path
 *   The path of the list, with any query.
 * @param string $permission
 *   The token permission the request needs.
 * @param string $key
 *   The key that holds the list in the response, or an empty string for a
 *   response that is the list.
 *
 * @return list<array<mixed>>
 *   The items of every page, up to 10 pages of 100.
 */
function github_list(\Closure $request, string $path, string $permission, string $key = ''): array {
  $items = [];

  for ($page = 1; $page <= 10; $page++) {
    $body = github_expect($request('GET', $path . (str_contains($path, '?') ? '&' : '?') . 'per_page=100&page=' . $page), $permission);
    $batch = github_items($key === '' ? $body : (is_array($body) ? ($body[$key] ?? []) : []));
    $items = [...$items, ...$batch];

    if (count($batch) < 100) {
      break;
    }
  }

  return $items;
}

/**
 * Read a scalar field of a map in a decoded response.
 *
 * @param array<mixed> $item
 *   The map.
 * @param string $key
 *   The field.
 *
 * @return string
 *   The value, or an empty string when the field is missing or not scalar.
 */
function github_field(array $item, string $key): string {
  $value = $item[$key] ?? NULL;

  return is_scalar($value) ? (string) $value : '';
}

/**
 * Configure the GitHub repository.
 *
 * Each setting reads the repository and changes only what differs, so a run
 * repeats safely. A setting that the token or the plan doesn't allow is
 * skipped, and the other settings still run.
 *
 * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool} $settings
 *   The settings that 'github_settings()' builds.
 * @param \Closure|null $request
 *   Sends a request, as 'github_request()' does. Defaults to that function.
 *
 * @return list<string>
 *   The line that reports each setting.
 *
 * @throws \Exception
 *   When a setting failed, with every line as the message.
 */
function github_configure(array $settings, ?\Closure $request = NULL): array {
  $request ??= github_request(...);
  $repository = $settings['repository'];

  github_check_origin($repository);

  $lines = [];
  $state = github_repository_state($request, $repository);

  // A repository that a failed push left empty gets its first push on the
  // next run.
  if ($state === NULL || github_repository_empty($request, $repository)) {
    if (!$settings['create']) {
      throw new \Exception(sprintf("GitHub repository %s does not exist, holds no commits, or the token can't access it. Answer yes to 'Create the repository' to create it and push the project.", $repository));
    }

    // Git rejects an invalid branch name, so the name is checked before the
    // repository exists.
    $branch = github_initial_branch();

    // An empty repository that was deleted after the questions asks no
    // visibility, so nothing decides the visibility of a new one.
    if ($state === NULL && $settings['visibility'] === NULL) {
      throw new \Exception(sprintf('GitHub repository %s no longer exists. Answer the questions again to choose the visibility of a new one.', $repository));
    }

    if ($state === NULL) {
      $lines[] = 'Repository: ' . github_create_repository($request, $repository, $settings['visibility'] === 'private');
    }
    // A repository that appeared after the visibility answer can be public
    // when private was asked for, so nothing is pushed to it.
    elseif ($settings['visibility'] !== NULL && (($state['private'] ?? FALSE) === TRUE) !== ($settings['visibility'] === 'private')) {
      throw new \Exception(sprintf('GitHub repository %s already exists and is not %s. Change its visibility on GitHub or answer the questions again.', $repository, $settings['visibility']));
    }

    $lines[] = 'Push: ' . github_push($repository, $branch);
    $state = github_repository_state($request, $repository) ?? throw new \Exception(sprintf('GitHub repository %s was created but could not be read.', $repository));
  }

  $failed = FALSE;

  foreach (github_sections($request, $repository, $state, $settings) as $label => $apply) {
    try {
      $lines[] = $label . ': ' . $apply();
    }
    catch (\RuntimeException $exception) {
      $skipped = in_array($exception->getCode(), [GITHUB_SKIPPED, GITHUB_FORBIDDEN], TRUE);
      $failed = $failed || !$skipped;
      $lines[] = sprintf('%s: %s (%s)', $label, $skipped ? 'skipped' : 'failed', $exception->getMessage());
    }
  }

  if ($failed) {
    throw new \Exception(implode("\n", $lines));
  }

  return $lines;
}

/**
 * Configure the GitHub repository as the last step of an installation.
 *
 * An installer in an empty directory removes the project when the install
 * fails, so a failure here reports its lines instead of failing the install.
 *
 * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool} $settings
 *   The settings that 'github_settings()' builds.
 *
 * @return list<string>
 *   The line that reports each setting, and the retry instruction after a
 *   failure.
 */
function github_install_step(array $settings): array {
  try {
    return github_configure($settings);
  }
  catch (\Exception $exception) {
    return [...explode("\n", $exception->getMessage()), GITHUB_RETRY];
  }
}

/**
 * Check whether the lines of the GitHub setup report a failure.
 *
 * @param array<mixed> $lines
 *   The lines that 'github_install_step()' returns, as the flow passes them.
 *
 * @return bool
 *   Whether the setup failed.
 */
function github_lines_failed(array $lines): bool {
  return in_array(GITHUB_RETRY, $lines, TRUE);
}

/**
 * List what the setup would change in the GitHub repository.
 *
 * Every write is answered without being sent, so each setting runs the steps
 * of 'github_configure()' and reports each difference it acts on as a plan
 * line. A setting that can't be read reports an UNREADABLE line, and one that
 * the plan or the visibility rules out a SKIPPED line. The rulesets, branch
 * protection, environments and secrets that the setup doesn't manage, but
 * that cover the same branches or deploy secrets, follow as UNMANAGED lines.
 *
 * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool} $settings
 *   The settings that 'github_settings()' builds.
 * @param \Closure|null $request
 *   Sends a request, as 'github_request()' does. Defaults to that function.
 *
 * @return list<string>
 *   The plan lines, in the order of the settings.
 *
 * @throws \Exception
 *   When the repository doesn't exist, holds no commits or can't be read.
 */
function github_plan(array $settings, ?\Closure $request = NULL): array {
  $read = github_read_only($request ?? github_request(...));
  $repository = $settings['repository'];

  github_check_origin($repository);

  $state = github_repository_state($read, $repository);

  if ($state === NULL || github_repository_empty($read, $repository)) {
    throw new \Exception(sprintf("GitHub repository %s does not exist, holds no commits, or the token can't access it, so it has no settings to compare.", $repository));
  }

  $lines = [];
  $plan = static function (string $line) use (&$lines): void {
    $lines[] = $line;
  };

  foreach (github_sections($read, $repository, $state, $settings, $plan) as $label => $apply) {
    try {
      $apply();
    }
    catch (\RuntimeException $exception) {
      $status = $exception->getCode() === GITHUB_SKIPPED ? 'SKIPPED' : 'UNREADABLE';
      $plan(sprintf('%s %s (%s)', $status, str_replace(' ', '_', strtolower($label)), $exception->getMessage()));
    }
  }

  github_plan_unmanaged($read, $repository, $state, $settings['settings'], $plan);

  return $lines;
}

/**
 * Wrap a request function so that it sends only reads.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 *
 * @return \Closure
 *   Sends a GET through the wrapped function, and answers any other request
 *   with 'GITHUB_DRY_RUN' without sending it.
 */
function github_read_only(\Closure $request): \Closure {
  $unsent = ['status' => GITHUB_DRY_RUN, 'body' => NULL, 'message' => ''];

  return static fn(string $method, string $path, ?array $body = NULL): array => $method === 'GET' ? $request($method, $path, $body) : $unsent;
}

/**
 * Report what the setup doesn't manage but that overlaps what it manages.
 *
 * Rulesets of other names, classic branch protection on the branches that
 * the default branch ruleset covers, other environments that hold a deploy
 * secret and organization secrets named like a deploy secret are reported.
 * A read that fails reports an UNREADABLE line, because GitHub answers 404
 * for a token without access as for a missing setting.
 *
 * @param \Closure $request
 *   Sends a read, as 'github_read_only()' returns it.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array $state
 *   The repository, as GitHub returns it.
 * @param list<string> $selected
 *   The selected settings, as keys of 'github_settings_options()'.
 * @param \Closure $plan
 *   Receives each plan line.
 */
function github_plan_unmanaged(\Closure $request, string $repository, array $state, array $selected, \Closure $plan): void {
  $path = 'repos/' . $repository;
  $reads = [];

  if (array_intersect(['tag_ruleset', 'branch_ruleset'], $selected) !== []) {
    $reads['rulesets'] = static function () use ($request, $path, $plan): void {
      $managed = [['tags', 'tag'], ['default-branch', 'branch']];

      foreach (github_list($request, $path . '/rulesets?includes_parents=true', 'Administration: read') as $ruleset) {
        $source = github_field($ruleset, 'source_type') === '' ? 'Repository' : github_field($ruleset, 'source_type');

        if ($source === 'Repository' && in_array([github_field($ruleset, 'name'), github_field($ruleset, 'target')], $managed, TRUE)) {
          continue;
        }

        $plan(sprintf('UNMANAGED ruleset %s target=%s source=%s', github_plan_value(github_field($ruleset, 'name')), github_plan_value(github_field($ruleset, 'target')), github_plan_value($source)));
      }
    };
  }

  if (in_array('branch_ruleset', $selected, TRUE)) {
    $reads['branch_protection'] = static function () use ($request, $path, $state, $plan): void {
      $default_branch = (string) ($state['default_branch'] ?? 'main');
      $admin = ($state['permissions']['admin'] ?? FALSE) === TRUE;

      foreach (github_list($request, $path . '/branches?protected=true', 'Metadata: read') as $branch) {
        $name = github_field($branch, 'name');

        if ($name !== $default_branch && !workflow_branches_match(GITHUB_MAJOR_BRANCH_PATTERNS, $name)) {
          continue;
        }

        $response = $request('GET', $path . '/branches/' . rawurlencode($name) . '/protection');

        try {
          github_expect($response, 'Administration: read');
          $plan(sprintf('UNMANAGED branch_protection %s', github_plan_value($name)));
        }
        catch (\RuntimeException $exception) {
          // Only an admin's 404 means that the branch has no protection.
          if ($response['status'] !== 404 || !$admin) {
            $plan(sprintf('UNREADABLE branch_protection %s (%s)', github_plan_value($name), $exception->getMessage()));
          }
        }
      }
    };
  }

  if (in_array('release_environment', $selected, TRUE)) {
    $reads['environments'] = static function () use ($request, $path, $plan): void {
      foreach (github_list($request, $path . '/environments', 'Actions: read', 'environments') as $environment) {
        $name = github_field($environment, 'name');

        if (in_array(strtolower($name), [GITHUB_RELEASE_ENVIRONMENT, GITHUB_CANARY_ENVIRONMENT], TRUE)) {
          continue;
        }

        $secrets = array_intersect(GITHUB_DEPLOY_SECRETS, github_secret_names($request, $path . '/environments/' . rawurlencode($name) . '/secrets', 'Environments: read'));

        if ($secrets !== []) {
          $plan(sprintf('UNMANAGED environment %s secrets=%s', github_plan_value($name), implode(',', $secrets)));
        }
      }
    };

    $reads['organization_secrets'] = static function () use ($request, $path, $plan): void {
      foreach (array_intersect(GITHUB_DEPLOY_SECRETS, github_secret_names($request, $path . '/actions/organization-secrets', 'Secrets: read')) as $name) {
        $plan(sprintf('UNMANAGED secret %s source=organization', $name));
      }
    };
  }

  foreach ($reads as $name => $read) {
    try {
      $read();
    }
    catch (\RuntimeException $exception) {
      $plan(sprintf('UNREADABLE %s (%s)', $name, $exception->getMessage()));
    }
  }
}

/**
 * Ignore a plan line, for a setup that applies the settings.
 *
 * @param string $line
 *   The plan line.
 */
function github_no_plan(string $line): void {
}

/**
 * Format a name or a value of a plan line.
 *
 * A string without a space, a quote, an equals sign or a control character
 * stays as it is, so a line splits on spaces. Any other value, such as a
 * label name with a space or a list, is written as JSON, which escapes the
 * control characters of a name that a collaborator chose.
 *
 * @param mixed $value
 *   The value.
 *
 * @return string
 *   The value as a single token.
 */
function github_plan_value(mixed $value): string {
  return match (TRUE) {
    is_bool($value) => $value ? 'true' : 'false',
    $value === NULL => 'null',
    is_string($value) && preg_match('/^[^\s"=\x00-\x1f\x7f]+$/D', $value) === 1 => $value,
    default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
  };
}

/**
 * Build a plan line.
 *
 * @param string $kind
 *   What the line is about, such as 'RULESET'.
 * @param string $name
 *   The name of the item, such as 'default-branch'.
 * @param string $action
 *   'ADD', 'SET', 'REMOVE', 'MOVE' or 'KEEP'.
 * @param string ...$details
 *   The tokens that follow, already formatted.
 *
 * @return string
 *   The line.
 */
function github_plan_line(string $kind, string $name, string $action, string ...$details): string {
  return implode(' ', [$kind, github_plan_value($name), $action, ...$details]);
}

/**
 * Build the plan line of a value that changes.
 *
 * @param string $kind
 *   What the line is about, such as 'SETTING'.
 * @param string $name
 *   The name of the item, such as 'allow_merge_commit'.
 * @param string $field
 *   The field of the item that changes, already formatted, or an empty
 *   string when the item is the value.
 * @param mixed $old
 *   The current value.
 * @param mixed $new
 *   The value the setup sets.
 *
 * @return string
 *   The line, such as 'SETTING allow_merge_commit SET true -> false'.
 */
function github_plan_set(string $kind, string $name, string $field, mixed $old, mixed $new): string {
  $tokens = [...($field === '' ? [] : [$field]), github_plan_value($old), '->', github_plan_value($new)];

  return github_plan_line($kind, $name, 'SET', ...$tokens);
}

/**
 * Check whether a plan holds a difference.
 *
 * Every line other than a KEEP, UNMANAGED or SKIPPED line names a difference
 * or a setting that can't be read, so the repository can't be shown to match.
 *
 * @param list<string> $lines
 *   The plan lines.
 *
 * @return bool
 *   Whether a line names a difference.
 */
function github_plan_holds_changes(array $lines): bool {
  foreach ($lines as $line) {
    if (preg_match('/^(?:UNMANAGED|SKIPPED) |^\S+ (?:"(?:[^"\\\\]|\\\\.)*"|[^"\s]\S*) KEEP(?: |$)/', $line) !== 1) {
      return TRUE;
    }
  }

  return FALSE;
}

/**
 * Check that the 'origin' remote names the repository to configure.
 *
 * A created repository is pushed to 'origin', so a remote that names another
 * repository stops the setup before anything changes. Both the fetch URL and
 * every push URL are checked, because git pushes to the push URLs.
 *
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @throws \Exception
 *   When 'origin' names another repository.
 */
function github_check_origin(string $repository): void {
  // A linked worktree has a '.git' file rather than a directory.
  if (!file_exists('.git')) {
    return;
  }

  $urls = [];

  foreach ([['remote', 'get-url', 'origin'], ['remote', 'get-url', '--push', '--all', 'origin']] as $arguments) {
    [$exit_code, $output] = github_git($arguments, FALSE);

    if ($exit_code === 0) {
      $urls = [...$urls, ...array_filter(array_map(trim(...), explode("\n", $output)))];
    }
  }

  foreach (array_unique($urls) as $url) {
    if (!github_url_names($url, $repository)) {
      throw new \Exception(sprintf("GitHub repository %s does not match the 'origin' remote %s. Change the answer or the remote.", $repository, $url));
    }
  }
}

/**
 * Check whether a git remote URL names a GitHub repository.
 *
 * @param string $url
 *   The remote URL.
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @return bool
 *   Whether the URL points to the repository on GitHub or on the server in
 *   'INSTALL_GITHUB_URL'.
 */
function github_url_names(string $url, string $repository): bool {
  $named = github_repository_from_url($url) ?? (string) preg_replace('/\.git$/', '', rtrim($url, '/'));

  return strcasecmp($named, $repository) === 0 || strcasecmp($named, github_git_url() . '/' . $repository) === 0;
}

/**
 * Check whether a GitHub repository holds no commits.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @return bool
 *   Whether the repository has no branch.
 *
 * @throws \RuntimeException
 *   When the branches can't be read, so nothing is pushed on a guess.
 */
function github_repository_empty(\Closure $request, string $repository): bool {
  return github_expect($request('GET', 'repos/' . $repository . '/branches?per_page=1'), 'Metadata: read') === [];
}

/**
 * Read the paths of the installers within the current directory.
 *
 * @return list<string>
 *   The path of the running installer relative to the current directory, when
 *   it runs from there, and the downloaded installer in 'INSTALL_BOOTSTRAP'
 *   that ran it.
 */
function github_installer_path(): array {
  $file = realpath(__FILE__);
  $cwd = realpath((string) getcwd());
  $paths = [];

  if ($file !== FALSE && $cwd !== FALSE && str_starts_with($file, $cwd . DIRECTORY_SEPARATOR)) {
    $paths[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($cwd) + 1));
  }

  $bootstrap = trim((string) getenv('INSTALL_BOOTSTRAP'));

  if ($bootstrap !== '') {
    $paths[] = $bootstrap;
  }

  return array_values(array_unique($paths));
}

/**
 * Mark the project as committed by the GitHub setup, or read the mark.
 *
 * @param bool $committed
 *   Whether to mark the project as committed.
 *
 * @return bool
 *   Whether the GitHub setup committed the project.
 */
function github_committed(bool $committed = FALSE): bool {
  static $value = FALSE;

  $value = $value || $committed;

  return $value;
}

/**
 * Pick the branch that the first push of a project goes to.
 *
 * In a git repository, it is the current branch. Otherwise it is the first
 * 'push' branch of the test workflow that is a branch name rather than a
 * pattern, because the workflows run on those branches only. A filter of
 * patterns that match '1.x', such as '[0-9]+.x', names the first release
 * branch of a Drupal.org project.
 *
 * @return string
 *   The branch.
 *
 * @throws \Exception
 *   When the current branch can't be read.
 */
function github_initial_branch(): string {
  if (file_exists('.git')) {
    return trim(github_git(['symbolic-ref', '--short', 'HEAD'])[1]);
  }

  $file = '.github/workflows/test.yml';
  $branches = is_file($file) ? array_map(workflow_scalar(...), workflow_push_branches((string) file_get_contents($file))) : [];

  foreach ($branches as $branch) {
    if (strpbrk($branch, '*?+[!\\') === FALSE && github_git(['check-ref-format', '--branch', $branch], FALSE)[0] === 0) {
      return $branch;
    }
  }

  return $branches !== [] && workflow_branches_match($branches, '1.x') ? '1.x' : 'main';
}

/**
 * List the settings to apply, in order.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array $state
 *   The repository, as GitHub returns it.
 * @param array{repository: string, create: bool, visibility: string|null, settings: list<string>, labels_prune: bool} $settings
 *   The settings that 'github_settings()' builds.
 * @param \Closure|null $plan
 *   Receives each plan line in a dry run, or NULL when the settings apply.
 *
 * @return array<string, \Closure(): string>
 *   Map of the label of each selected setting to the function that applies it
 *   and reports the change.
 */
function github_sections(\Closure $request, string $repository, array $state, array $settings, ?\Closure $plan = NULL): array {
  $private = ($state['private'] ?? FALSE) === TRUE;
  $default_branch = (string) ($state['default_branch'] ?? 'main');
  $selected = array_flip($settings['settings']);
  $sections = [];
  // A dry run creates no environment, so the deploy secrets are compared with
  // the environments that the environment settings would create.
  $planned_environments = $plan instanceof \Closure ? [GITHUB_RELEASE_ENVIRONMENT, GITHUB_CANARY_ENVIRONMENT] : [];
  $plan ??= github_no_plan(...);

  if (isset($selected['general'])) {
    $sections['General settings'] = static fn(): string => github_apply_general($request, $repository, $state, $plan);
  }

  if (isset($selected['labels'])) {
    $sections['Labels'] = static fn(): string => github_apply_labels($request, $repository, $settings['labels_prune'], $plan);
  }

  if (isset($selected['security'])) {
    $sections['Secret scanning'] = static fn(): string => github_apply_secret_scanning($request, $repository, $state, $plan);
    $sections['Dependabot alerts'] = static fn(): string => github_apply_dependabot_alerts($request, $repository, $plan);
    $sections['Private vulnerability reporting'] = static fn(): string => github_apply_vulnerability_reporting($request, $repository, $private, $plan);
    $sections['Workflow token'] = static fn(): string => github_apply_workflow_token($request, $repository, $plan);
  }

  if (isset($selected['immutable_releases'])) {
    $sections['Immutable releases'] = static fn(): string => github_apply_immutable_releases($request, $repository, $plan);
  }

  if (isset($selected['release_environment'])) {
    $sections['Release environment'] = static fn(): string => github_apply_release_environment($request, $repository, $default_branch, $plan);
    $sections['Canary environment'] = static fn(): string => github_apply_canary_environment($request, $repository, $default_branch, $plan);
    $sections['Deploy secrets'] = static fn(): string => github_apply_deploy_secrets($request, $repository, $plan, $planned_environments);
  }

  if (isset($selected['tag_ruleset'])) {
    $sections['Tag ruleset'] = static fn(): string => github_apply_ruleset($request, $repository, github_tag_ruleset(), $plan);
  }

  if (isset($selected['branch_ruleset'])) {
    $sections['Default branch ruleset'] = static function () use ($request, $repository, $private, $default_branch, $plan): string {
      $checks = github_required_checks($private, $default_branch);
      $tools = github_code_scanning_tools($private, $default_branch);

      return github_apply_ruleset($request, $repository, github_branch_ruleset($checks, github_major_branches_checked($private, $checks), $tools), $plan);
    };
  }

  return $sections;
}

/**
 * Read a GitHub repository.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 *
 * @return array|null
 *   The repository, as GitHub returns it, or NULL when it does not exist or
 *   the token can't access it.
 *
 * @throws \RuntimeException
 *   When the request fails for another reason.
 */
function github_repository_state(\Closure $request, string $repository): ?array {
  $response = $request('GET', 'repos/' . $repository);

  if ($response['status'] === 404) {
    return NULL;
  }

  return (array) github_expect($response, 'Metadata: read');
}

/**
 * Create a GitHub repository.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param bool $private
 *   Whether the repository is private.
 *
 * @return string
 *   What was created.
 */
function github_create_repository(\Closure $request, string $repository, bool $private): string {
  [$owner, $name] = explode('/', $repository, 2);
  $user = (array) github_expect($request('GET', 'user'), 'Metadata: read');
  $path = strcasecmp($owner, github_field($user, 'login')) === 0 ? 'user/repos' : 'orgs/' . $owner . '/repos';

  try {
    github_expect($request('POST', $path, ['name' => $name, 'private' => $private]), 'Administration: write', [201]);
  }
  catch (\RuntimeException $exception) {
    throw new \Exception(sprintf('Could not create GitHub repository %s: %s.', $repository, $exception->getMessage()), 0, $exception);
  }

  return sprintf('created %s (%s)', $repository, $private ? 'private' : 'public');
}

/**
 * Commit the project when it has no commit, and push it.
 *
 * The repository on GitHub holds no commits yet.
 *
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param string $branch
 *   The branch to push, as 'github_initial_branch()' picks it.
 *
 * @return string
 *   What was pushed.
 */
function github_push(string $repository, string $branch): string {
  if (!file_exists('.git')) {
    github_git(['init', '--initial-branch=' . $branch]);
  }

  $notes = [];

  if (github_git(['rev-parse', '--verify', '--quiet', 'HEAD'], FALSE)[0] !== 0) {
    if (trim(github_git(['config', 'user.email'], FALSE)[1]) === '') {
      throw new \Exception('Set your git email with \'git config --global user.email "you@example.com"\' to commit the project before it is pushed.');
    }

    // The checksum files verified the download, and the installer that runs
    // the setup can sit in the project as a download of its own.
    $excluded = [...RELEASE_CHECKSUM_FILES, ...github_installer_path()];
    $excludes = array_map(static fn(string $file): string => ':(exclude)' . $file, $excluded);
    github_git(['add', '--all', '--', '.', ...$excludes]);
    // A file staged before the setup stays in the index through 'add'.
    github_git(['rm', '-r', '--cached', '--quiet', '--ignore-unmatch', '--', ...$excluded]);

    // The update skill reads the release of the project from this message.
    $version = template_version(TEMPLATE_VERSION);
    $message = $version === NULL ? 'Initial commit.' : sprintf('Updated scaffold to %s.', $version);
    github_git(['commit', '--quiet', '--message', $message]);
    github_committed(TRUE);
    $notes[] = 'committed the project';
  }
  elseif (trim(github_git(['status', '--porcelain'])[1]) !== '') {
    $notes[] = 'uncommitted changes stay local';
  }

  if (github_git(['remote', 'get-url', 'origin'], FALSE)[0] !== 0) {
    github_git(['remote', 'add', 'origin', github_git_url() . '/' . $repository . '.git']);
  }

  // A 'url.<base>.insteadOf' rule can send the push of a new remote elsewhere.
  github_check_origin($repository);

  // The token goes through the environment, so it appears in no command line
  // and no git config file.
  // Only the branch goes out: a tag pushed before the tag ruleset and the
  // release environment exist would deploy without an approval.
  $refspec = 'refs/heads/' . $branch . ':refs/heads/' . $branch;
  github_git(['push', '--quiet', '--no-follow-tags', '--set-upstream', 'origin', $refspec], TRUE, [
    'GIT_CONFIG_COUNT' => '1',
    'GIT_CONFIG_KEY_0' => 'http.' . github_git_url() . '/.extraheader',
    'GIT_CONFIG_VALUE_0' => 'AUTHORIZATION: basic ' . base64_encode('x-access-token:' . github_token()),
    'GIT_TERMINAL_PROMPT' => '0',
  ]);

  return implode(', ', ['pushed ' . $branch, ...$notes]);
}

/**
 * Run git in the current directory.
 *
 * @param array<int, string> $arguments
 *   The git arguments.
 * @param bool $required
 *   Whether a non-zero exit code throws.
 * @param array<string, string> $env
 *   Variables added to the environment.
 *
 * @return array{int, string}
 *   The exit code and the output.
 *
 * @throws \Exception
 *   When the command fails and is required.
 */
function github_git(array $arguments, bool $required = TRUE, array $env = []): array {
  $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
  $process = proc_open(['git', ...$arguments], $descriptors, $pipes, NULL, $env === [] ? NULL : [...getenv(), ...$env]);

  if (!is_resource($process)) {
    // @codeCoverageIgnoreStart
    throw new \Exception('Could not run git.');
    // @codeCoverageIgnoreEnd
  }

  // Both pipes are drained together, so a hook that fills the error pipe
  // can't block git while the output is read.
  stream_set_blocking($pipes[1], FALSE);
  stream_set_blocking($pipes[2], FALSE);
  $output = '';
  $error = '';

  while (!feof($pipes[1]) || !feof($pipes[2])) {
    $output_chunk = (string) fread($pipes[1], 8192);
    $error_chunk = (string) fread($pipes[2], 8192);
    $output .= $output_chunk;
    $error .= $error_chunk;

    if ($output_chunk === '' && $error_chunk === '') {
      usleep(10000);
    }
  }

  fclose($pipes[1]);
  fclose($pipes[2]);
  $exit_code = proc_close($process);

  if ($required && $exit_code !== 0) {
    throw new \Exception(sprintf("'git %s' failed: %s", $arguments[0], trim($error . $output)));
  }

  return [$exit_code, $output];
}

/**
 * Apply the general settings.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array $state
 *   The repository, as GitHub returns it.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_general(\Closure $request, string $repository, array $state, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $desired = [
    'allow_merge_commit' => FALSE,
    'allow_squash_merge' => TRUE,
    'allow_rebase_merge' => TRUE,
    'squash_merge_commit_title' => 'PR_TITLE',
    'squash_merge_commit_message' => 'BLANK',
    'allow_auto_merge' => TRUE,
    'allow_update_branch' => TRUE,
    'delete_branch_on_merge' => TRUE,
    'has_issues' => TRUE,
    'has_wiki' => FALSE,
    'has_projects' => FALSE,
    'has_discussions' => FALSE,
  ];

  $changes = array_filter($desired, static fn(mixed $value, string $key): bool => ($state[$key] ?? NULL) !== $value, ARRAY_FILTER_USE_BOTH);

  if ($changes === []) {
    return 'unchanged';
  }

  foreach ($changes as $key => $value) {
    $plan(github_plan_set('SETTING', $key, '', $state[$key] ?? NULL, $value));
  }

  // GitHub validates the squash title and message as a pair.
  if (isset($changes['squash_merge_commit_title']) || isset($changes['squash_merge_commit_message'])) {
    $changes['squash_merge_commit_title'] = $desired['squash_merge_commit_title'];
    $changes['squash_merge_commit_message'] = $desired['squash_merge_commit_message'];
  }

  github_expect($request('PATCH', 'repos/' . $repository, $changes), 'Administration: write');

  return 'updated ' . implode(', ', array_keys($changes));
}

/**
 * Define the labels of the repository.
 *
 * @return array<string, array{string, string}>
 *   Map of label name to its color and description.
 */
function github_labels(): array {
  return [
    'AUTOMERGE' => ['934BF4', 'Pull request has been approved and set to automerge'],
    'BLOCKED' => ['D93F0B', 'Issue or pull request is blocked'],
    'CONFLICT' => ['BC143E', 'Pull request has a conflict that needs to be resolved before it can be merged'],
    'Dependencies' => ['62E795', 'Pull request was raised automatically by a dependency bot'],
    'DO NOT MERGE' => ['D93F0B', 'Do not merge this pull request'],
    'Do not review' => ['D93F0B', 'Do not review this pull request'],
    'Needs review' => ['5319E7', 'Pull request needs a review from assigned developers'],
    'Ready for test' => ['0E8A16', 'Pull request is ready for manual testing'],
    'Ready to be merged' => ['C2E0C6', 'Pull request is ready to be merged (assigned after testing is complete)'],
    'Requires more work' => [
      'B60205',
      'Pull request was reviewed and reviewer(s) asked to work further on the pull request',
    ],
    'UPSTREAM' => ['FBCA04', 'Issue or pull request is related to an upstream project'],
    'URGENT' => ['D93F0B', 'Pull request needs to be urgently reviewed'],
  ];
}

/**
 * Apply the labels.
 *
 * GitHub matches label names without regard to case, so a label that differs
 * only in case is renamed rather than duplicated.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param bool $prune
 *   Whether to delete the labels that are not in the list.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference and each label that stays as it
 *   is outside the list. Defaults to none.
 *
 * @return string
 *   The number of labels created, updated, unchanged and deleted.
 */
function github_apply_labels(\Closure $request, string $repository, bool $prune, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $existing = [];

  foreach (github_list($request, 'repos/' . $repository . '/labels', 'Issues: read') as $label) {
    $existing[strtolower(github_field($label, 'name'))] = $label;
  }

  $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];

  foreach (github_labels() as $name => [$color, $description]) {
    $current = $existing[strtolower($name)] ?? NULL;
    unset($existing[strtolower($name)]);

    if ($current === NULL) {
      $label = ['name' => $name, 'color' => $color, 'description' => $description];
      $plan(github_plan_line('LABEL', $name, 'ADD', 'color=' . github_plan_value($color), 'description=' . github_plan_value($description)));
      github_expect($request('POST', 'repos/' . $repository . '/labels', $label), 'Issues: write', [201]);
      $counts['created']++;
      continue;
    }

    if (github_field($current, 'name') === $name && strcasecmp(github_field($current, 'color'), $color) === 0 && github_field($current, 'description') === $description) {
      $counts['unchanged']++;
      continue;
    }

    foreach (['name' => $name, 'color' => $color, 'description' => $description] as $field => $value) {
      // GitHub stores a color in either case.
      $differs = $field === 'color' ? strcasecmp(github_field($current, $field), $value) !== 0 : github_field($current, $field) !== $value;

      if ($differs) {
        $plan(github_plan_set('LABEL', github_field($current, 'name'), $field, github_field($current, $field), $value));
      }
    }

    $label = ['new_name' => $name, 'color' => $color, 'description' => $description];
    github_expect($request('PATCH', 'repos/' . $repository . '/labels/' . rawurlencode(github_field($current, 'name')), $label), 'Issues: write');
    $counts['updated']++;
  }

  foreach ($existing as $label) {
    $plan(github_plan_line('LABEL', github_field($label, 'name'), $prune ? 'REMOVE' : 'KEEP'));
  }

  if ($prune) {
    foreach ($existing as $label) {
      github_expect($request('DELETE', 'repos/' . $repository . '/labels/' . rawurlencode(github_field($label, 'name'))), 'Issues: write', [204]);
    }

    $counts['deleted'] = count($existing);
  }

  return implode(', ', array_map(static fn(string $key, int $count): string => $count . ' ' . $key, array_keys($counts), $counts));
}

/**
 * Turn on secret scanning and push protection.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array $state
 *   The repository, as GitHub returns it.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_secret_scanning(\Closure $request, string $repository, array $state, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);

  // Secret scanning on a private repository needs GitHub Secret Protection.
  if (($state['private'] ?? FALSE) === TRUE) {
    throw new \RuntimeException('needs a public repository', GITHUB_SKIPPED);
  }

  $features = array_filter(['secret_scanning', 'secret_scanning_push_protection'], static fn(string $feature): bool => ($state['security_and_analysis'][$feature]['status'] ?? '') !== 'enabled');

  if ($features === []) {
    return 'unchanged';
  }

  foreach ($features as $feature) {
    $plan(github_plan_set('SETTING', $feature, '', $state['security_and_analysis'][$feature]['status'] ?? NULL, 'enabled'));
  }

  github_expect($request('PATCH', 'repos/' . $repository, ['security_and_analysis' => array_fill_keys($features, ['status' => 'enabled'])]), 'Administration: write');

  return 'enabled ' . implode(', ', $features);
}

/**
 * Turn on Dependabot alerts.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param \Closure|null $plan
 *   Receives a plan line for the difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_dependabot_alerts(\Closure $request, string $repository, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository . '/vulnerability-alerts';
  $response = $request('GET', $path);

  // GitHub answers 204 when the alerts are on and 404 when they are off.
  if ($response['status'] !== 404) {
    github_expect($response, 'Administration: read', [204]);

    return 'unchanged';
  }

  $plan(github_plan_set('SETTING', 'vulnerability_alerts', '', FALSE, TRUE));
  github_expect($request('PUT', $path), 'Administration: write', [204]);

  return 'enabled';
}

/**
 * Turn on private vulnerability reporting.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param bool $private
 *   Whether the repository is private.
 * @param \Closure|null $plan
 *   Receives a plan line for the difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_vulnerability_reporting(\Closure $request, string $repository, bool $private, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);

  if ($private) {
    throw new \RuntimeException('needs a public repository', GITHUB_SKIPPED);
  }

  $path = 'repos/' . $repository . '/private-vulnerability-reporting';

  if ((((array) github_expect($request('GET', $path), 'Administration: read'))['enabled'] ?? FALSE) === TRUE) {
    return 'unchanged';
  }

  $plan(github_plan_set('SETTING', 'private_vulnerability_reporting', '', FALSE, TRUE));
  github_expect($request('PUT', $path), 'Administration: write', [204]);

  return 'enabled';
}

/**
 * Make the default workflow token read-only.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param \Closure|null $plan
 *   Receives a plan line for the difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_workflow_token(\Closure $request, string $repository, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository . '/actions/permissions/workflow';
  $current = ((array) github_expect($request('GET', $path), 'Administration: read'))['default_workflow_permissions'] ?? NULL;

  if ($current === 'read') {
    return 'unchanged';
  }

  $plan(github_plan_set('SETTING', 'default_workflow_permissions', '', $current, 'read'));
  github_expect($request('PUT', $path, ['default_workflow_permissions' => 'read']), 'Administration: write', [204]);

  return 'set to read-only';
}

/**
 * Turn on immutable releases.
 *
 * GitHub can still report the setting as off right after turning it on, so
 * it is read back and turned on 1 more time.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param \Closure|null $plan
 *   Receives a plan line for the difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_immutable_releases(\Closure $request, string $repository, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository . '/immutable-releases';
  $read = static function () use ($request, $path): array {
    $response = $request('GET', $path);

    return $response['status'] === 404 ? [] : (array) github_expect($response, 'Administration: read');
  };

  $current = $read();

  if (($current['enforced_by_owner'] ?? FALSE) === TRUE) {
    return 'unchanged (enforced by the owner)';
  }

  if (($current['enabled'] ?? FALSE) === TRUE) {
    return 'unchanged';
  }

  $plan(github_plan_set('SETTING', 'immutable_releases', '', FALSE, TRUE));

  for ($attempt = 1; $attempt <= 2; $attempt++) {
    $response = $request('PUT', $path);
    github_expect($response, 'Administration: write', [204]);

    // A dry run sent nothing, so reading the setting back would find it off.
    if ($response['status'] === GITHUB_DRY_RUN || ($read()['enabled'] ?? FALSE) === TRUE) {
      return 'enabled';
    }
  }

  throw new \RuntimeException('still disabled after 2 attempts');
}

/**
 * Create or update the environment that gates the deployment of a tag.
 *
 * It requires a review from the token's user, unless it already names
 * reviewers, and allows that user to approve their own deployment.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param string $default_branch
 *   The default branch of the repository.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_release_environment(\Closure $request, string $repository, string $default_branch, ?\Closure $plan = NULL): string {
  $body = static function (?array $environment) use ($request): ?array {
    $user = (array) github_expect($request('GET', 'user'), 'Metadata: read');

    return github_release_environment_body($environment, (int) github_field($user, 'id'));
  };

  return github_apply_environment($request, $repository, GITHUB_RELEASE_ENVIRONMENT, $default_branch, $body, ' with a required review', $plan);
}

/**
 * Create or update the environment of the branch deployments.
 *
 * It has no reviewers, and an existing one keeps its protection rules.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param string $default_branch
 *   The default branch of the repository.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_canary_environment(\Closure $request, string $repository, string $default_branch, ?\Closure $plan = NULL): string {
  return github_apply_environment($request, $repository, GITHUB_CANARY_ENVIRONMENT, $default_branch, github_canary_environment_body(...), '', $plan);
}

/**
 * Create or update a deployment environment that allows the major branches.
 *
 * The environment allows the branches of 'github_environment_branches()',
 * and every other branch and tag policy goes, such as a '1.x' that an earlier
 * setup named. A pull request job runs on its merge ref, so it can't enter
 * the environment or read its secrets.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param string $name
 *   The environment.
 * @param string $default_branch
 *   The default branch of the repository.
 * @param \Closure $body
 *   Takes the environment, or NULL when it does not exist, and returns the
 *   body of the PUT that brings it up to date, or NULL when it needs none.
 * @param string $suffix
 *   The text that ends the report of a change.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_environment(\Closure $request, string $repository, string $name, string $default_branch, \Closure $body, string $suffix = '', ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository . '/environments/' . $name;
  $response = $request('GET', $path);
  $environment = $response['status'] === 404 ? NULL : (array) github_expect($response, 'Actions: read');
  $update = $body($environment);

  if ($environment === NULL) {
    $plan(github_plan_line('ENVIRONMENT', $name, 'ADD'));
  }

  if ($update !== NULL) {
    $current = github_environment_rules($environment);
    $current['deployment_branch_policy'] = $environment['deployment_branch_policy'] ?? NULL;
    $current['can_admins_bypass'] = $environment['can_admins_bypass'] ?? NULL;

    foreach ($update as $key => $value) {
      if (github_normalize($current[$key] ?? NULL) !== github_normalize($value)) {
        $plan(github_plan_set('ENVIRONMENT', $name, $key, $current[$key] ?? NULL, $value));
      }
    }

    github_expect($request('PUT', $path, $update), 'Administration: write');
  }

  // GitHub refuses a branch policy unless the environment uses custom ones.
  $policy = ($update ?? $environment)['deployment_branch_policy'] ?? NULL;
  $wanted = github_environment_branches($default_branch);
  $missing = $wanted;
  $obsolete = [];
  $removed = [];

  // A new environment has no policies to list.
  if ($environment !== NULL && ($policy['custom_branch_policies'] ?? FALSE) === TRUE) {
    foreach (github_list($request, $path . '/deployment-branch-policies', 'Actions: read', 'branch_policies') as $policy) {
      if (github_field($policy, 'type') === 'branch' && in_array(github_field($policy, 'name'), $wanted, TRUE)) {
        $missing = array_values(array_diff($missing, [github_field($policy, 'name')]));

        continue;
      }

      $obsolete[] = $policy;
    }
  }

  // The new policies go first, so a failed request leaves the old ones in
  // place and the default branch can still deploy.
  foreach ($missing as $branch) {
    $plan(github_plan_line('ENVIRONMENT', $name, 'ADD', 'deployment_branch_policy', github_plan_value($branch)));
    github_expect($request('POST', $path . '/deployment-branch-policies', ['name' => $branch, 'type' => 'branch']), 'Administration: write');
  }

  foreach ($obsolete as $policy) {
    $plan(github_plan_line('ENVIRONMENT', $name, 'REMOVE', sprintf('deployment_%s_policy', github_field($policy, 'type') === '' ? 'branch' : github_field($policy, 'type')), github_plan_value(github_field($policy, 'name'))));
    github_expect($request('DELETE', $path . '/deployment-branch-policies/' . github_field($policy, 'id')), 'Administration: write', [204]);
    $removed[] = github_field($policy, 'name');
  }

  $branches = join_list($wanted);
  $removed_note = $removed === [] ? '' : sprintf(', removing %s', join_list($removed));

  if ($environment === NULL) {
    return sprintf('created %s for %s%s', $name, $branches, $suffix);
  }

  return $update === NULL && $missing === [] && $removed === [] ? 'unchanged' : sprintf('updated %s for %s%s%s', $name, $branches, $suffix, $removed_note);
}

/**
 * List the branch policies of a deployment environment.
 *
 * A deployment job runs on 'workflow_run', whose ref is always the default
 * branch, so the default branch must match a policy. Every major branch, such
 * as '2.x', can be the default branch, so 'GITHUB_MAJOR_BRANCH_PATTERNS'
 * cover them, and a default branch they don't match, such as 'main', goes
 * first by name.
 *
 * @param string $default_branch
 *   The default branch of the repository.
 *
 * @return non-empty-list<string>
 *   The branch policy names.
 */
function github_environment_branches(string $default_branch): array {
  $policies = GITHUB_MAJOR_BRANCH_PATTERNS;

  // The workflow filter syntax reads '[0-9]' as 'fnmatch' does.
  if (!workflow_branches_match($policies, $default_branch)) {
    array_unshift($policies, $default_branch);
  }

  return $policies;
}

/**
 * Read the protection rules of an environment as the body of a PUT.
 *
 * A PUT replaces the protection rules, so a body that changes the branch
 * policy carries the rules the environment already has.
 *
 * @param array|null $environment
 *   The environment, as GitHub returns it, or NULL when it does not exist.
 *
 * @return array{wait_timer?: int, prevent_self_review?: bool, reviewers?: list<array{type: string, id: int}>}
 *   The wait timer and the reviewers of the environment.
 */
function github_environment_rules(?array $environment): array {
  $rules = [];

  foreach ((array) ($environment['protection_rules'] ?? []) as $rule) {
    if (($rule['type'] ?? '') === 'wait_timer') {
      $rules['wait_timer'] = (int) $rule['wait_timer'];
    }

    if (($rule['type'] ?? '') === 'required_reviewers') {
      $rules['prevent_self_review'] = ($rule['prevent_self_review'] ?? FALSE) === TRUE;
      $rules['reviewers'] = [];

      foreach ((array) ($rule['reviewers'] ?? []) as $reviewer) {
        $rules['reviewers'][] = ['type' => (string) $reviewer['type'], 'id' => (int) $reviewer['reviewer']['id']];
      }
    }
  }

  return $rules;
}

/**
 * Build the body that brings the release environment up to date.
 *
 * @param array|null $environment
 *   The environment, as GitHub returns it, or NULL when it does not exist.
 * @param int $reviewer_id
 *   The user to require a review from when the environment names none.
 *
 * @return array|null
 *   The body, or NULL when the environment needs no change.
 */
function github_release_environment_body(?array $environment, int $reviewer_id): ?array {
  $custom = ($environment['deployment_branch_policy']['custom_branch_policies'] ?? FALSE) === TRUE;
  $body = ['deployment_branch_policy' => GITHUB_CUSTOM_BRANCH_POLICY, ...github_environment_rules($environment)];
  $reviewers = $body['reviewers'] ?? [];

  // GitHub lets administrators bypass the reviewers unless this is off.
  $bypass = ($environment['can_admins_bypass'] ?? TRUE) !== FALSE;

  if ($environment !== NULL && $custom && $reviewers !== [] && !$bypass) {
    return NULL;
  }

  $body['prevent_self_review'] ??= FALSE;
  $body['reviewers'] = $reviewers === [] ? [['type' => 'User', 'id' => $reviewer_id]] : $reviewers;
  $body['can_admins_bypass'] = FALSE;

  return $body;
}

/**
 * Build the body that brings the canary environment up to date.
 *
 * GitHub creates a missing environment with no branch restriction on its
 * first deployment, and protected branches can include other branches, so
 * both switch to custom policies. The protection rules stay as they are.
 *
 * @param array|null $environment
 *   The environment, as GitHub returns it, or NULL when it does not exist.
 *
 * @return array|null
 *   The body, or NULL when the environment needs no change.
 */
function github_canary_environment_body(?array $environment): ?array {
  if (($environment['deployment_branch_policy']['custom_branch_policies'] ?? FALSE) === TRUE) {
    return NULL;
  }

  $body = ['deployment_branch_policy' => GITHUB_CUSTOM_BRANCH_POLICY, ...github_environment_rules($environment)];

  if (is_bool($environment['can_admins_bypass'] ?? NULL)) {
    $body['can_admins_bypass'] = $environment['can_admins_bypass'];
  }

  return $body;
}

/**
 * Report where the deploy secrets live, and where they should.
 *
 * The installer can't write a secret value, so this reads only the names. A
 * job reads a repository secret when its environment has none, so a pull
 * request can read the repository copies. 'deploy.yml' reads the deploy
 * switch from a repository variable, so a repository secret of that name is
 * reported with or without the environments.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param \Closure|null $plan
 *   Receives a plan line for each secret to move or add, and for each deploy
 *   secret that stays in the repository. Defaults to none.
 * @param list<string> $planned_environments
 *   The environments that count as present with no secrets, such as the ones
 *   a dry run would create.
 *
 * @return string
 *   What to change, or 'unchanged'.
 */
function github_apply_deploy_secrets(\Closure $request, string $repository, ?\Closure $plan = NULL, array $planned_environments = []): string {
  $plan ??= github_no_plan(...);
  $path = 'repos/' . $repository;
  // GitHub matches environment names without regard to case.
  $environments = array_map(static fn(array $environment): string => strtolower(github_field($environment, 'name')), github_list($request, $path . '/environments', 'Actions: read', 'environments'));
  $names = [GITHUB_RELEASE_ENVIRONMENT, GITHUB_CANARY_ENVIRONMENT];
  $repository_secrets = github_secret_names($request, $path . '/actions/secrets', 'Secrets: read');
  $in_repository = array_values(array_intersect(GITHUB_DEPLOY_SECRETS, $repository_secrets));
  $proceed = [];

  if (in_array(GITHUB_PROCEED_SECRET, $repository_secrets, TRUE)) {
    $plan(github_plan_line('SECRET', GITHUB_PROCEED_SECRET, 'MOVE', 'secret', '->', 'variable'));
    $proceed[] = sprintf('move %s into a repository variable, then delete the secret', GITHUB_PROCEED_SECRET);
  }

  // A private repository has no environments without a paid plan.
  if (array_diff($names, $environments, $planned_environments) !== []) {
    foreach ($in_repository as $secret) {
      $plan(github_plan_line('SECRET', $secret, 'KEEP', 'repository'));
    }

    $stay = sprintf('stay in the repository, which has no %s and %s environments', ...$names);

    return implode('; ', [$stay, ...$proceed]);
  }

  foreach ($in_repository as $secret) {
    $plan(github_plan_line('SECRET', $secret, 'MOVE', 'repository', '->', implode(',', $names)));
  }

  $parts = $in_repository === [] ? [] : [sprintf('move %s into %s and %s, then delete them from the repository', join_list($in_repository), ...$names)];
  $missing = [];

  // The move above covers the repository copies, so only the other secrets
  // count as missing.
  foreach ($names as $name) {
    $present = in_array($name, $environments, TRUE) ? github_secret_names($request, $path . '/environments/' . $name . '/secrets', 'Environments: read') : [];
    $missing[$name] = array_values(array_diff(GITHUB_DEPLOY_SECRETS, $present, $in_repository));
  }

  foreach (GITHUB_DEPLOY_SECRETS as $secret) {
    $targets = array_keys(array_filter($missing, static fn(array $secrets): bool => in_array($secret, $secrets, TRUE)));

    if ($targets !== []) {
      $plan(github_plan_line('SECRET', $secret, 'ADD', implode(',', $targets)));
    }
  }

  if ($missing[GITHUB_RELEASE_ENVIRONMENT] === $missing[GITHUB_CANARY_ENVIRONMENT]) {
    $missing = $missing[GITHUB_RELEASE_ENVIRONMENT] === [] ? [] : [implode(' and ', $names) => $missing[GITHUB_RELEASE_ENVIRONMENT]];
  }

  foreach (array_filter($missing) as $name => $secrets) {
    $parts[] = sprintf('add %s to %s', join_list($secrets), $name);
  }

  $parts = [...$parts, ...$proceed];

  return $parts === [] ? 'unchanged' : implode('; ', $parts);
}

/**
 * List the names in a list of secrets.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $path
 *   The path of the list of secrets.
 * @param string $permission
 *   The token permission the request needs.
 *
 * @return list<string>
 *   The names of the secrets.
 */
function github_secret_names(\Closure $request, string $path, string $permission): array {
  return array_map(static fn(array $secret): string => github_field($secret, 'name'), github_list($request, $path, $permission, 'secrets'));
}

/**
 * Define the tag ruleset.
 *
 * A tag push starts a deployment, so only the maintain and admin roles can
 * create, move or delete a tag.
 *
 * @return array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>}
 *   The ruleset body, and the rule types, role IDs, rule parameters and rule
 *   lists it manages.
 */
function github_tag_ruleset(): array {
  return [
    'body' => [
      'name' => 'tags',
      'target' => 'tag',
      'enforcement' => 'active',
      'conditions' => ['ref_name' => ['include' => ['~ALL'], 'exclude' => []]],
      'rules' => [['type' => 'creation'], ['type' => 'update'], ['type' => 'deletion']],
      'bypass_actors' => [github_role_actor(GITHUB_ROLE_MAINTAIN), github_role_actor(GITHUB_ROLE_ADMIN)],
    ],
    'rule_types' => ['creation', 'update', 'deletion'],
    'actor_ids' => [GITHUB_ROLE_MAINTAIN, GITHUB_ROLE_ADMIN],
    'managed_parameters' => [],
    'merged_lists' => [],
  ];
}

/**
 * Define the default branch ruleset.
 *
 * It protects the default branch and every major branch, such as '2.x', the
 * same way, since any of them can be the default branch.
 *
 * A project can have 1 developer, so the pull request rule requires no
 * approval other than a code owner's review of the paths that a CODEOWNERS
 * file assigns. An update keeps the other parameters of an existing pull
 * request rule, such as its required approvals.
 *
 * The code scanning rule blocks a merge on a CodeQL error or a security alert
 * of high severity or above. An update keeps the tools of an existing code
 * scanning rule with their thresholds, and adds the missing ones.
 *
 * @param list<string> $checks
 *   The required checks. Without any, the ruleset keeps the checks it has.
 * @param bool $major_branches
 *   Whether the ruleset covers the major branches too. A project whose
 *   workflows run only on the default branch covers that branch alone.
 * @param list<string> $tools
 *   The code scanning tools whose results are required. Without any, the
 *   ruleset keeps the code scanning rule it has.
 *
 * @return array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>}
 *   The ruleset body, and the rule types, role IDs, rule parameters and rule
 *   lists it manages.
 */
function github_branch_ruleset(array $checks, bool $major_branches = TRUE, array $tools = []): array {
  $major_refs = $major_branches ? array_map(static fn(string $pattern): string => 'refs/heads/' . $pattern, GITHUB_MAJOR_BRANCH_PATTERNS) : [];
  $refs = ['~DEFAULT_BRANCH', ...$major_refs];
  $pull_request = [
    'required_approving_review_count' => 0,
    'dismiss_stale_reviews_on_push' => FALSE,
    'require_code_owner_review' => TRUE,
    'require_last_push_approval' => FALSE,
    'required_review_thread_resolution' => FALSE,
  ];
  $rules = [
    ['type' => 'deletion'],
    ['type' => 'non_fast_forward'],
    ['type' => 'pull_request', 'parameters' => $pull_request],
  ];
  $rule_types = ['deletion', 'non_fast_forward', 'pull_request'];

  if ($checks !== []) {
    $rules[] = [
      'type' => 'required_status_checks',
      'parameters' => [
        'strict_required_status_checks_policy' => TRUE,
        'do_not_enforce_on_create' => FALSE,
        'required_status_checks' => array_map(static fn(string $check): array => [
          'context' => $check,
          'integration_id' => GITHUB_ACTIONS_APP_ID,
        ], $checks),
      ],
    ];
    $rule_types[] = 'required_status_checks';
  }

  if ($tools !== []) {
    $rules[] = [
      'type' => 'code_scanning',
      'parameters' => [
        'code_scanning_tools' => array_map(static fn(string $tool): array => [
          'tool' => $tool,
          'security_alerts_threshold' => 'high_or_higher',
          'alerts_threshold' => 'errors',
        ], $tools),
      ],
    ];
    $rule_types[] = 'code_scanning';
  }

  return [
    'body' => [
      'name' => 'default-branch',
      'target' => 'branch',
      'enforcement' => 'active',
      'conditions' => ['ref_name' => ['include' => $refs, 'exclude' => []]],
      'rules' => $rules,
      'bypass_actors' => [github_role_actor(GITHUB_ROLE_ADMIN)],
    ],
    'rule_types' => $rule_types,
    'actor_ids' => [GITHUB_ROLE_ADMIN],
    'managed_parameters' => ['pull_request' => ['require_code_owner_review']],
    'merged_lists' => ['code_scanning' => ['code_scanning_tools', 'tool']],
  ];
}

/**
 * Build the bypass actor of a repository role.
 *
 * @param int $id
 *   The role ID.
 *
 * @return array{actor_id: int, actor_type: string, bypass_mode: string}
 *   The bypass actor.
 */
function github_role_actor(int $id): array {
  return ['actor_id' => $id, 'actor_type' => 'RepositoryRole', 'bypass_mode' => 'always'];
}

/**
 * Create or update a ruleset.
 *
 * The ruleset is found by its name, so a ruleset of another name stays as it
 * is. An update keeps the rules and bypass actors that the ruleset doesn't
 * manage. For a rule type in 'managed_parameters', it also keeps the
 * parameters of the existing rule outside that list, such as the required
 * approvals of a pull request rule. It keeps the required checks that
 * 'github_kept_checks()' finds outside the ruleset's integrations too, such
 * as the 'codecov/patch' check of the Codecov app. For a rule type in
 * 'merged_lists', it keeps the items of the existing list and adds the items
 * whose key value it lacks.
 *
 * @param \Closure $request
 *   Sends a request, as 'github_request()' does.
 * @param string $repository
 *   The repository, as 'owner/name'.
 * @param array{body: array, rule_types: list<string>, actor_ids: list<int>, managed_parameters: array<string, list<string>>, merged_lists: array<string, array{string, string}>} $ruleset
 *   The ruleset, as 'github_branch_ruleset()' defines it.
 * @param \Closure|null $plan
 *   Receives a plan line for each difference and each kept item that differs
 *   from the ruleset's own. Defaults to none.
 *
 * @return string
 *   What changed.
 */
function github_apply_ruleset(\Closure $request, string $repository, array $ruleset, ?\Closure $plan = NULL): string {
  $plan ??= github_no_plan(...);
  $body = $ruleset['body'];
  $path = 'repos/' . $repository . '/rulesets';
  $id = NULL;

  foreach (github_list($request, $path . '?includes_parents=false', 'Administration: read') as $item) {
    $own = in_array(github_field($item, 'source_type'), ['', 'Repository'], TRUE);

    if ($own && github_field($item, 'name') === $body['name'] && github_field($item, 'target') === $body['target']) {
      $id = (int) github_field($item, 'id');
      break;
    }
  }

  $parameters = array_column($body['rules'], 'parameters', 'type');
  $checks = array_column((array) ($parameters['required_status_checks']['required_status_checks'] ?? []), 'context');
  $tools = array_column((array) ($parameters['code_scanning']['code_scanning_tools'] ?? []), 'tool');
  $details = $body['name'] . ($checks === [] ? '' : sprintf(' with %d required checks: %s', count($checks), implode('; ', $checks)));
  $scanning = $tools === [] ? '' : sprintf(' and code scanning results from %s', implode(', ', $tools));

  if ($id === NULL) {
    $plan(github_plan_line('RULESET', $body['name'], 'ADD', 'target=' . github_plan_value($body['target']), 'enforcement=' . github_plan_value($body['enforcement'])));

    foreach (github_ruleset_changes([], $body) as $change) {
      $plan(github_plan_line('RULESET', $body['name'], ...$change));
    }

    github_expect($request('POST', $path, $body), 'Administration: write', [201]);

    return 'created ' . $details . $scanning;
  }

  $existing = (array) github_expect($request('GET', $path . '/' . $id), 'Administration: read');
  $existing_rules = github_items($existing['rules'] ?? []);
  $existing_parameters = array_column($existing_rules, 'parameters', 'type');

  $kept_checks = [];
  $name = $body['name'];
  $keep = static function (string ...$details) use ($plan, $name): void {
    $plan(github_plan_line('RULESET', $name, 'KEEP', ...$details));
  };

  foreach ($body['rules'] as $index => $rule) {
    $managed = $ruleset['managed_parameters'][$rule['type']] ?? NULL;
    $kept = $existing_parameters[$rule['type']] ?? NULL;

    if ($managed !== NULL && is_array($kept)) {
      $body['rules'][$index]['parameters'] = array_replace($rule['parameters'], $kept, array_intersect_key($rule['parameters'], array_flip($managed)));

      foreach (array_diff_key($kept, array_flip($managed)) as $parameter => $value) {
        if (array_key_exists($parameter, $rule['parameters']) && github_normalize($value) !== github_normalize($rule['parameters'][$parameter])) {
          $keep($rule['type'] . '.' . $parameter, github_plan_value($value));
        }
      }
    }

    if ($rule['type'] === 'required_status_checks' && is_array($kept)) {
      $managed_checks = $rule['parameters']['required_status_checks'];
      $kept_checks = github_kept_checks($managed_checks, github_items($kept['required_status_checks'] ?? []));
      $body['rules'][$index]['parameters']['required_status_checks'] = [...$managed_checks, ...$kept_checks];

      foreach ($kept_checks as $check) {
        $keep('required_status_check', github_plan_value(github_field($check, 'context')));
      }
    }

    [$list, $key] = $ruleset['merged_lists'][$rule['type']] ?? [NULL, NULL];

    if ($list !== NULL && is_array($kept)) {
      $kept_items = github_items($kept[$list] ?? []);
      $kept_keys = array_map(static fn(array $item): string => github_field($item, $key), $kept_items);
      $added = array_filter($rule['parameters'][$list], static fn(array $item): bool => !in_array($item[$key], $kept_keys, TRUE));
      $body['rules'][$index]['parameters'][$list] = [...$kept_items, ...array_values($added)];

      foreach ($kept_items as $item) {
        if (!in_array(github_normalize($item), array_map(github_normalize(...), $rule['parameters'][$list]), TRUE)) {
          $keep(github_plan_item($list), github_plan_value(github_field($item, $key)));
        }
      }
    }
  }

  if ($kept_checks !== []) {
    $details .= sprintf(', keeping other checks: %s', implode('; ', array_map(static fn(array $check): string => github_field($check, 'context'), $kept_checks)));
  }

  $details .= $scanning;

  $kept_rules = array_filter($existing_rules, static fn(array $rule): bool => !in_array(github_field($rule, 'type'), $ruleset['rule_types'], TRUE));
  $kept_actors = array_filter(github_items($existing['bypass_actors'] ?? []), static fn(array $actor): bool => github_field($actor, 'actor_type') !== 'RepositoryRole' || !in_array((int) github_field($actor, 'actor_id'), $ruleset['actor_ids'], TRUE));
  $body['rules'] = [...$body['rules'], ...array_values($kept_rules)];
  $body['bypass_actors'] = [...$body['bypass_actors'], ...array_values($kept_actors)];

  foreach ($kept_rules as $rule) {
    $keep('rule', github_plan_value(github_field($rule, 'type')));
  }

  foreach ($kept_actors as $actor) {
    $keep('bypass_actor', github_plan_actor($actor));
  }

  $current = array_intersect_key($existing, $body);

  if (github_normalize($current) === github_normalize($body)) {
    return 'unchanged';
  }

  // A body that differs only in order changes nothing that a line names.
  $changes = github_ruleset_changes($current, $body) ?: [['SET', 'order']];

  foreach ($changes as $change) {
    $plan(github_plan_line('RULESET', $body['name'], ...$change));
  }

  github_expect($request('PUT', $path . '/' . $id, $body), 'Administration: write');

  return 'updated ' . $details;
}

/**
 * List the changes between a ruleset and the body that replaces it.
 *
 * A list is compared by the identity of its items: a required check by its
 * context, a code scanning tool by its name and a bypass actor by its type
 * and ID, so an item that only moves within its list names no change.
 *
 * @param array $current
 *   The ruleset, as GitHub returns it, limited to the keys of the body, or an
 *   empty array for a ruleset that doesn't exist.
 * @param array $body
 *   The body that replaces it.
 *
 * @return list<list<string>>
 *   The action and the formatted tokens of each change, such as
 *   ['SET', 'enforcement', 'evaluate', '->', 'active'].
 */
function github_ruleset_changes(array $current, array $body): array {
  $list_keys = ['required_status_checks' => 'context', 'code_scanning_tools' => 'tool'];
  $changes = [];

  if (array_key_exists('enforcement', $current) && $current['enforcement'] !== ($body['enforcement'] ?? NULL)) {
    $enforcement = github_plan_value($current['enforcement']);
    $changes[] = ['SET', 'enforcement', $enforcement, '->', github_plan_value($body['enforcement'] ?? NULL)];
  }

  foreach (['include', 'exclude'] as $list) {
    $old = array_map(strval(...), (array) ($current['conditions']['ref_name'][$list] ?? []));
    $new = array_map(strval(...), (array) ($body['conditions']['ref_name'][$list] ?? []));

    foreach (array_diff($new, $old) as $ref) {
      $changes[] = ['ADD', 'ref_name.' . $list, github_plan_value($ref)];
    }

    foreach (array_diff($old, $new) as $ref) {
      $changes[] = ['REMOVE', 'ref_name.' . $list, github_plan_value($ref)];
    }
  }

  $old_rules = array_column(github_items($current['rules'] ?? []), NULL, 'type');
  $new_rules = array_column(github_items($body['rules'] ?? []), NULL, 'type');

  foreach ($new_rules as $type => $rule) {
    $added = !isset($old_rules[$type]);
    $old_parameters = $added ? [] : (array) ($old_rules[$type]['parameters'] ?? []);
    $new_parameters = (array) ($rule['parameters'] ?? []);

    // A new rule names its scalar parameters on its own line.
    if ($added) {
      $scalars = array_filter($new_parameters, static fn(mixed $value): bool => !is_array($value));
      $assignments = array_map(static fn(string $key, mixed $value): string => $key . '=' . github_plan_value($value), array_keys($scalars), $scalars);
      $changes[] = ['ADD', 'rule', github_plan_value((string) $type), ...$assignments];
    }

    foreach (array_keys($new_parameters + $old_parameters) as $parameter) {
      $old = $old_parameters[$parameter] ?? NULL;
      $new = $new_parameters[$parameter] ?? NULL;

      if (isset($list_keys[$parameter])) {
        $key = $list_keys[$parameter];
        $keyed = static fn(mixed $items): array => array_column(github_items($items), NULL, $key);
        $changes = [...$changes, ...github_plan_list_changes(github_plan_item($parameter), $keyed($old), $keyed($new))];

        continue;
      }

      if (($added && !is_array($new)) || github_normalize($old) === github_normalize($new)) {
        continue;
      }

      $changes[] = ['SET', $type . '.' . $parameter, github_plan_value($old), '->', github_plan_value($new)];
    }
  }

  foreach (array_keys(array_diff_key($old_rules, $new_rules)) as $type) {
    $changes[] = ['REMOVE', 'rule', github_plan_value((string) $type)];
  }

  $actors = static function (mixed $items): array {
    $items = github_items($items);

    return array_combine(array_map(github_plan_actor(...), $items), $items);
  };

  $old_actors = $actors($current['bypass_actors'] ?? []);
  $new_actors = $actors($body['bypass_actors'] ?? []);

  return [...$changes, ...github_plan_list_changes('bypass_actor', $old_actors, $new_actors)];
}

/**
 * List the changes between 2 lists of items keyed by their identity.
 *
 * @param string $item
 *   The name of an item, such as 'required_status_check'.
 * @param array<array-key, array<mixed>> $old
 *   The current items, keyed by identity.
 * @param array<array-key, array<mixed>> $new
 *   The items that replace them, keyed by identity.
 *
 * @return list<list<string>>
 *   An 'ADD' for each new identity, a 'SET' for each field that changes in
 *   an item of both lists and a 'REMOVE' for each identity that goes.
 */
function github_plan_list_changes(string $item, array $old, array $new): array {
  $changes = [];

  foreach ($new as $id => $value) {
    if (!array_key_exists($id, $old)) {
      $changes[] = ['ADD', $item, github_plan_value((string) $id)];

      continue;
    }

    foreach (array_keys($value + $old[$id]) as $field) {
      if (github_normalize($old[$id][$field] ?? NULL) === github_normalize($value[$field] ?? NULL)) {
        continue;
      }

      $old_value = github_plan_value($old[$id][$field] ?? NULL);
      $new_value = github_plan_value($value[$field] ?? NULL);
      $changes[] = ['SET', $item, github_plan_value((string) $id), (string) $field, $old_value, '->', $new_value];
    }
  }

  foreach (array_keys(array_diff_key($old, $new)) as $id) {
    $changes[] = ['REMOVE', $item, github_plan_value((string) $id)];
  }

  return $changes;
}

/**
 * Name an item of a list parameter of a rule.
 *
 * @param string $list
 *   The parameter, such as 'required_status_checks'.
 *
 * @return string
 *   The name of 1 item, such as 'required_status_check'.
 */
function github_plan_item(string $list): string {
  return (string) preg_replace('/s$/', '', $list);
}

/**
 * Name a bypass actor of a ruleset by its type and ID.
 *
 * @param array<mixed> $actor
 *   The bypass actor, as GitHub returns it.
 *
 * @return string
 *   The identity, such as 'RepositoryRole:5'.
 */
function github_plan_actor(array $actor): string {
  return github_field($actor, 'actor_type') . ':' . github_field($actor, 'actor_id');
}

/**
 * List the existing required checks that a ruleset doesn't manage.
 *
 * A ruleset manages the checks of the integrations its own checks are bound
 * to. A check of another integration, or of none, stays, unless a managed
 * check has the same context and replaces it.
 *
 * @param list<array<mixed>> $checks
 *   The required checks of the ruleset.
 * @param list<array<mixed>> $existing_checks
 *   The required checks of the existing rule.
 *
 * @return list<array<mixed>>
 *   The existing checks to keep, in their order.
 */
function github_kept_checks(array $checks, array $existing_checks): array {
  $integrations = array_column($checks, 'integration_id');
  $contexts = array_column($checks, 'context');

  return array_values(array_filter($existing_checks, static fn(array $check): bool => !in_array($check['integration_id'] ?? NULL, $integrations, TRUE) && !in_array($check['context'] ?? NULL, $contexts, TRUE)));
}

/**
 * Sort the keys of every map in a value, so equal values compare equal.
 *
 * @param mixed $value
 *   The value.
 *
 * @return mixed
 *   The value with sorted keys.
 */
function github_normalize(mixed $value): mixed {
  if (!is_array($value)) {
    return $value;
  }

  $value = array_map(github_normalize(...), $value);

  if (!array_is_list($value)) {
    ksort($value);
  }

  return $value;
}

/**
 * List the checks that the default branch ruleset requires.
 *
 * They are the jobs that the project's workflows run on a pull request to the
 * default branch, read from the workflow files, so they match the jobs of the
 * project as it is.
 *
 * @param bool $private
 *   Whether the repository is private.
 * @param string $default_branch
 *   The default branch, which the ruleset protects.
 *
 * @return list<string>
 *   The check names.
 */
function github_required_checks(bool $private, string $default_branch): array {
  $checks = [];

  foreach (GITHUB_REQUIRED_CHECK_WORKFLOWS as $file) {
    $checks = [...$checks, ...github_workflow_checks($file, $private, $default_branch)];
  }

  return array_values(array_unique($checks));
}

/**
 * List the code scanning tools that the default branch ruleset requires.
 *
 * A workflow that reports required checks and runs the CodeQL analysis in a
 * job of those checks uploads CodeQL results on every pull request to the
 * default branch. A private repository needs GitHub Advanced Security for the
 * upload, so it requires no tool.
 *
 * @param bool $private
 *   Whether the repository is private.
 * @param string $default_branch
 *   The default branch, which the ruleset protects.
 *
 * @return list<string>
 *   The tool names, as code scanning reports them.
 */
function github_code_scanning_tools(bool $private, string $default_branch): array {
  if ($private) {
    return [];
  }

  foreach (GITHUB_REQUIRED_CHECK_WORKFLOWS as $file) {
    if (github_workflow_checks($file, $private, $default_branch) === []) {
      continue;
    }

    if (workflow_runs_action_on_pull_request((string) file_get_contents($file), 'github/codeql-action/analyze')) {
      return ['CodeQL'];
    }
  }

  return [];
}

/**
 * List the checks that a workflow reports on a pull request to a branch.
 *
 * @param string $file
 *   The workflow file.
 * @param bool $private
 *   Whether the repository is private.
 * @param string $branch
 *   The branch that the pull request targets.
 *
 * @return list<string>
 *   The check names, or an empty list when the workflow can't be shown to
 *   report them on every such pull request.
 */
function github_workflow_checks(string $file, bool $private, string $branch): array {
  // The code scanning upload on a private repository needs GitHub Advanced
  // Security, so its job would fail and block every merge.
  if (!is_file($file) || ($private && $file === '.github/workflows/audit.yml')) {
    return [];
  }

  $content = (string) file_get_contents($file);

  // A required check that never runs on a pull request to the branch blocks
  // every merge.
  $included = array_map(workflow_scalar(...), workflow_event_branches($content, 'pull_request'));
  $ignored = array_map(workflow_scalar(...), workflow_event_branches($content, 'pull_request', 'branches-ignore'));

  if (!workflow_branches_match($included, $branch) || ($ignored !== [] && workflow_branches_match($ignored, $branch))) {
    return [];
  }

  // A path filter skips the workflow on a pull request that changes no
  // matching file, so its checks would never report there.
  if (workflow_event_branches($content, 'pull_request', 'paths') !== [] || workflow_event_branches($content, 'pull_request', 'paths-ignore') !== []) {
    return [];
  }

  // A trigger written as an inline mapping holds filters that this reader
  // doesn't parse, so its checks can't be shown to run.
  if (!in_array(workflow_event_value($content, 'pull_request'), ['', '{}', 'null', '~'], TRUE)) {
    return [];
  }

  // A check reports on the head of a pull request only when the workflow
  // runs on both its opening and every push to it.
  $types = array_map(workflow_scalar(...), workflow_event_branches($content, 'pull_request', 'types'));

  if ($types !== [] && array_diff(['opened', 'synchronize'], $types) !== []) {
    return [];
  }

  return workflow_check_names($content);
}

/**
 * Check whether a pull request to a major branch reports the required checks.
 *
 * A ruleset requires its checks on every branch it covers, so a major branch
 * whose pull requests run no 'test.yml' would never merge. 1 branch of each
 * of 'GITHUB_MAJOR_BRANCH_PATTERNS' stands in for the rest, such as '11.x'.
 *
 * @param bool $private
 *   Whether the repository is private.
 * @param list<string> $checks
 *   The checks of the default branch, as 'github_required_checks()' lists
 *   them.
 *
 * @return bool
 *   Whether every major branch reports the same checks.
 */
function github_major_branches_checked(bool $private, array $checks): bool {
  foreach (GITHUB_MAJOR_BRANCH_PATTERNS as $pattern) {
    if (github_required_checks($private, str_replace('[0-9]', '1', $pattern)) !== $checks) {
      return FALSE;
    }
  }

  return TRUE;
}

/**
 * Check whether a branch filter of a workflow trigger includes a branch.
 *
 * GitHub applies the patterns in order: a pattern that starts with '!'
 * excludes the branches it matches, and a later pattern can include them
 * again.
 *
 * @param array<int, string> $patterns
 *   The filter, as glob patterns, or an empty array for no filter.
 * @param string $branch
 *   The branch.
 *
 * @return bool
 *   Whether the filter includes the branch, or TRUE for no filter.
 */
function workflow_branches_match(array $patterns, string $branch): bool {
  if ($patterns === []) {
    return TRUE;
  }

  $included = FALSE;

  foreach ($patterns as $pattern) {
    $negated = str_starts_with($pattern, '!');
    $regex = workflow_glob_regex($negated ? substr($pattern, 1) : $pattern);

    if (@preg_match('#^' . $regex . '$#', $branch) === 1) {
      $included = !$negated;
    }
  }

  return $included;
}

/**
 * Convert a branch filter pattern of a workflow trigger to a regex.
 *
 * GitHub reads '*' as any characters but '/', '**' as any characters, '?' as
 * 0 or 1 and '+' as 1 or more of the character before it, and '[...]' as 1
 * character of a set or range. A backslash makes the character after it
 * literal.
 *
 * @param string $pattern
 *   The pattern, without a leading '!'.
 *
 * @return string
 *   The regex, without delimiters, for the '#' delimiter.
 */
function workflow_glob_regex(string $pattern): string {
  $regex = '';
  $length = strlen($pattern);

  for ($index = 0; $index < $length; $index++) {
    $char = $pattern[$index];

    if ($char === '\\' && $index + 1 < $length) {
      $index++;
      $regex .= preg_quote($pattern[$index], '#');
      continue;
    }

    if ($char === '*') {
      $double = ($pattern[$index + 1] ?? '') === '*';
      $regex .= $double ? '.*' : '[^/]*';
      $index += $double ? 1 : 0;
      continue;
    }

    // A quantifier with nothing before it matches itself.
    if (($char === '?' || $char === '+') && $regex !== '') {
      $regex .= $char;
      continue;
    }

    $end = $char === '[' ? strpos($pattern, ']', $index + 1) : FALSE;

    if ($end !== FALSE) {
      $regex .= '[' . addcslashes(substr($pattern, $index + 1, $end - $index - 1), '\\#') . ']';
      $index = $end;
      continue;
    }

    $regex .= preg_quote($char, '#');
  }

  return $regex;
}

/**
 * List the check names that a workflow reports on a pull request.
 *
 * It reads the subset of YAML that the shipped workflows use: a job's 'name'
 * and 'if' on 1 line, and a matrix as an 'include' list of flat entries. A
 * job whose name uses a matrix value it can't resolve, or whose 'if' rules
 * out a pull request, reports no name.
 *
 * @param string $content
 *   The workflow file.
 *
 * @return list<string>
 *   The check names, or an empty list when the workflow has no
 *   'pull_request' trigger.
 */
function workflow_check_names(string $content): array {
  if (!workflow_has_pull_request_trigger($content)) {
    return [];
  }

  // Each job's name template, its 'if' condition and its matrix entries.
  $templates = [];
  $conditions = [];
  $matrices = [];
  $job = NULL;
  $in_jobs = FALSE;
  $include_indent = NULL;

  foreach (preg_split('/\R/', $content) ?: [] as $line) {
    $trimmed = trim($line);

    if ($trimmed === '' || str_starts_with($trimmed, '#')) {
      continue;
    }

    $indent = strlen($line) - strlen(ltrim($line));

    if ($indent === 0) {
      $in_jobs = $trimmed === 'jobs:';
      continue;
    }

    if (!$in_jobs) {
      continue;
    }

    if ($indent === 2 && preg_match('/^([A-Za-z0-9_-]+):$/', $trimmed, $matches) === 1) {
      $job = $matches[1];
      $templates[$job] = NULL;
      $conditions[$job] = '';
      $matrices[$job] = [];
      $include_indent = NULL;
      continue;
    }

    if ($job === NULL) {
      continue;
    }

    if ($include_indent !== NULL && $indent <= $include_indent) {
      $include_indent = NULL;
    }

    if ($include_indent !== NULL) {
      if (str_starts_with($trimmed, '- ')) {
        $matrices[$job][] = [];
        $trimmed = substr($trimmed, 2);
      }

      $entry = array_key_last($matrices[$job]);

      if ($entry !== NULL && preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $trimmed, $matches) === 1) {
        $matrices[$job][$entry][$matches[1]] = workflow_scalar($matches[2]);
      }

      continue;
    }

    if ($trimmed === 'include:') {
      $include_indent = $indent;
      continue;
    }

    if ($indent === 4 && preg_match('/^name:\s*(.*)$/', $trimmed, $matches) === 1) {
      $templates[$job] = workflow_scalar($matches[1]);
    }

    if ($indent === 4 && preg_match('/^if:\s*(.*)$/', $trimmed, $matches) === 1) {
      $conditions[$job] = workflow_scalar($matches[1]);
    }
  }

  $names = [];

  foreach ($templates as $id => $template) {
    // GitHub names an unnamed matrix job after its matrix values, in a form
    // this reader doesn't render.
    if (workflow_condition_skips_pull_request($conditions[$id]) || ($template === NULL && $matrices[$id] !== [])) {
      continue;
    }

    foreach ($matrices[$id] === [] ? [[]] : $matrices[$id] as $matrix) {
      $name = workflow_job_name($template ?? $id, $matrix);

      if ($name !== NULL) {
        $names[] = $name;
      }
    }
  }

  return array_values(array_unique($names));
}

/**
 * Check whether an 'if' condition of a workflow rules out a pull request.
 *
 * @param string $condition
 *   The condition, or an empty string for none.
 *
 * @return bool
 *   Whether the condition compares the event name as not 'pull_request'.
 */
function workflow_condition_skips_pull_request(string $condition): bool {
  return preg_match("/github\.event_name\s*!=\s*'pull_request'/", $condition) === 1;
}

/**
 * Check whether a workflow runs an action on a pull request.
 *
 * The action counts only in a step of a job that reports a check on a pull
 * request, as 'workflow_check_names()' reads it, and only when the step's own
 * 'if' doesn't rule out a pull request.
 *
 * @param string $content
 *   The workflow file.
 * @param string $action
 *   The action, as 'owner/repository/path' without a version.
 *
 * @return bool
 *   Whether a pull request runs the action.
 */
function workflow_runs_action_on_pull_request(string $content, string $action): bool {
  $head = preg_match('/^jobs:\s*$/m', $content, $matches, PREG_OFFSET_CAPTURE) === 1 ? substr($content, 0, $matches[0][1]) : $content;
  $uses = '#^\s*(?:-\s+)?uses:\s*[\'"]?' . preg_quote($action, '#') . '@#m';
  $if = '/^\s*(?:-\s+)?if:\s*(.*)$/m';

  foreach (workflow_job_blocks($content) as $block) {
    if (workflow_check_names($head . "jobs:\n" . $block) === []) {
      continue;
    }

    foreach (workflow_steps($block) as $step) {
      $condition = preg_match($if, $step, $matches) === 1 ? workflow_scalar($matches[1]) : '';

      if (preg_match($uses, $step) === 1 && !workflow_condition_skips_pull_request($condition)) {
        return TRUE;
      }
    }
  }

  return FALSE;
}

/**
 * Split the jobs of a workflow into blocks.
 *
 * @param string $content
 *   The workflow file.
 *
 * @return array<string, string>
 *   Map of each job ID to its lines, with their indentation and without
 *   comment lines.
 */
function workflow_job_blocks(string $content): array {
  $blocks = [];
  $job = NULL;
  $in_jobs = FALSE;

  foreach (preg_split('/\R/', $content) ?: [] as $line) {
    $trimmed = trim($line);

    if ($trimmed === '' || str_starts_with($trimmed, '#')) {
      continue;
    }

    $indent = strlen($line) - strlen(ltrim($line));

    if ($indent === 0) {
      $in_jobs = $trimmed === 'jobs:';
      $job = NULL;
      continue;
    }

    if (!$in_jobs) {
      continue;
    }

    if ($indent === 2 && preg_match('/^([A-Za-z0-9_-]+):$/', $trimmed, $matches) === 1) {
      $job = $matches[1];
      $blocks[$job] = '';
    }

    if ($job !== NULL) {
      $blocks[$job] .= $line . "\n";
    }
  }

  return $blocks;
}

/**
 * Split the steps of a workflow job into blocks.
 *
 * @param string $block
 *   The job, as 'workflow_job_blocks()' returns it.
 *
 * @return list<string>
 *   The lines of each step.
 */
function workflow_steps(string $block): array {
  $steps = [];
  $steps_indent = NULL;
  $step_indent = NULL;

  foreach (preg_split('/\R/', $block) ?: [] as $line) {
    $trimmed = trim($line);

    if ($trimmed === '') {
      continue;
    }

    $indent = strlen($line) - strlen(ltrim($line));

    if ($trimmed === 'steps:') {
      $steps_indent = $indent;
      $step_indent = NULL;
      continue;
    }

    $is_item = str_starts_with($trimmed, '- ');

    // A key at the indentation of 'steps', or less, ends the list. A list
    // can sit at that same indentation.
    if ($steps_indent === NULL || $indent < $steps_indent || ($indent === $steps_indent && !$is_item)) {
      $steps_indent = NULL;
      continue;
    }

    if ($is_item && ($step_indent === NULL || $indent === $step_indent)) {
      $step_indent = $indent;
      $steps[] = '';
    }

    if ($steps !== []) {
      $steps[array_key_last($steps)] .= $line . "\n";
    }
  }

  return $steps;
}

/**
 * Check whether a workflow runs on a pull request.
 *
 * @param string $content
 *   The workflow file.
 *
 * @return bool
 *   Whether the top-level 'on' key lists the 'pull_request' event, as a map
 *   key, a list item or the only event. 'pull_request_target' doesn't count.
 */
function workflow_has_pull_request_trigger(string $content): bool {
  $in_on = FALSE;

  foreach (preg_split('/\R/', $content) ?: [] as $line) {
    if (trim($line) === '' || str_starts_with(trim($line), '#')) {
      continue;
    }

    if (!str_starts_with($line, ' ')) {
      if (preg_match('/^[\'"]?on[\'"]?:\s*(.*)$/', $line, $matches) !== 1) {
        $in_on = FALSE;
        continue;
      }

      $value = (string) preg_replace('/(^|\s)#.*$/', '', $matches[1]);

      if (preg_match('/(?:^|[\s\[,])pull_request(?:$|[\s\],])/', $value) === 1) {
        return TRUE;
      }

      $in_on = TRUE;
      continue;
    }

    if ($in_on && preg_match('/^  (?:- )?pull_request(?::.*)?$/', $line) === 1) {
      return TRUE;
    }
  }

  return FALSE;
}

/**
 * Read the value written after an event key of the top-level 'on' key.
 *
 * @param string $content
 *   The workflow YAML.
 * @param string $event
 *   The event, such as 'pull_request'.
 *
 * @return string
 *   The text after '<event>:' on its own line, the inline 'on' mapping when
 *   'on' holds one, or an empty string for a block value, a list item or an
 *   event that isn't there.
 */
function workflow_event_value(string $content, string $event): string {
  $in_on = FALSE;

  foreach (preg_split('/\R/', $content) ?: [] as $line) {
    if (trim($line) === '' || str_starts_with(trim($line), '#')) {
      continue;
    }

    if (!str_starts_with($line, ' ')) {
      $in_on = preg_match('/^[\'"]?on[\'"]?:\s*(.*)$/', $line, $matches) === 1;
      $value = $in_on ? trim((string) preg_replace('/(^|\s)#.*$/', '', $matches[1])) : '';

      if (str_starts_with($value, '{')) {
        return $value;
      }

      continue;
    }

    if ($in_on && preg_match('/^  ' . preg_quote($event, '/') . ':\s*(.*)$/', $line, $matches) === 1) {
      return trim((string) preg_replace('/(^|\s)#.*$/', '', $matches[1]));
    }
  }

  return '';
}

/**
 * Read a YAML scalar from a workflow file.
 *
 * @param string $value
 *   The text after the key.
 *
 * @return string
 *   The value without its quotes or trailing comment.
 */
function workflow_scalar(string $value): string {
  $value = trim($value);

  if (preg_match("/^'((?:[^']|'')*)'/", $value, $matches) === 1) {
    return str_replace("''", "'", $matches[1]);
  }

  if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"/', $value, $matches) === 1) {
    // 1 pass decodes each escape once, so an escaped backslash can't start
    // another escape. 'stripcslashes()' knows no '\u' or '\U'.
    return (string) preg_replace_callback('/\\\\(?:u([0-9a-fA-F]{4})|U([0-9a-fA-F]{8})|x[0-9a-fA-F]{2}|.)/s', static function (array $escape): string {
      $code = ($escape[1] ?? '') !== '' ? $escape[1] : ($escape[2] ?? '');

      return $code === '' ? stripcslashes($escape[0]) : html_entity_decode('&#x' . $code . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }, $matches[1]);
  }

  return trim((string) preg_replace('/\s+#.*$/', '', $value));
}

/**
 * Render the name of a job for 1 matrix entry.
 *
 * @param string $template
 *   The job name, with '${{ matrix.<key> }}' and
 *   '${{ matrix.<key> || '<default>' }}' expressions.
 * @param array<string, string> $matrix
 *   The matrix entry.
 *
 * @return string|null
 *   The name, or NULL when it holds an expression that can't be resolved.
 */
function workflow_job_name(string $template, array $matrix): ?string {
  $resolved = TRUE;

  $name = preg_replace_callback('/\$\{\{\s*(.+?)\s*\}\}/', static function (array $matches) use ($matrix, &$resolved): string {
    if (preg_match("/^matrix\.([A-Za-z0-9_-]+)(?:\s*\|\|\s*'([^']*)')?$/", $matches[1], $parts) !== 1) {
      $resolved = FALSE;

      return '';
    }

    $value = $matrix[$parts[1]] ?? '';

    if ($value === '' && !isset($parts[2])) {
      $resolved = FALSE;
    }

    return $value === '' ? ($parts[2] ?? '') : $value;
  }, $template);

  return $resolved ? (string) $name : NULL;
}

/**
 * Remove deselected development tools from the project.
 *
 * Removing a tool strips its '#;< DEV_<TOOL> ... #;> DEV_<TOOL>' blocks from
 * every project file. Markers for kept tools are stripped later by
 * 'remove_special_comments()'.
 *
 * It also removes the tool's files and directories listed in 'tool_specs()',
 * and the Claude permissions for its commands. The text in the tool's
 * 'replacements' is rewritten.
 *
 * The 'AGENTS.md' note on the quality tools that run in the build names only
 * the languages of the PHP and JavaScript linters that stay.
 *
 * '.eddy/CLAUDE.md' lists the steps for adding a tool.
 *
 * @param array<string> $tools_remove
 *   The machine names of the tools to remove.
 */
function remove_tools(array $tools_remove): void {
  $tools_remove = add_dependent_tools($tools_remove);
  $specs = tool_specs();
  $commands = [];

  foreach ($tools_remove as $tool) {
    if (!isset($specs[$tool])) {
      continue;
    }

    $spec = $specs[$tool];

    remove_tokens_with_content($spec['token']);

    $commands = [...$commands, ...($spec['commands'] ?? [])];

    foreach ($spec['files'] as $file) {
      @unlink($file);
    }

    foreach ($spec['dirs'] as $dir) {
      remove_dir($dir);
    }

    foreach ($spec['replacements'] ?? [] as $search => $replacement) {
      replace_string_content($search, $replacement);
    }
  }

  remove_claude_settings_commands($commands);

  // The NodeJS lint step of CI covers ESLint and Stylelint, so it goes only
  // when both are gone.
  $nodejs_lint = array_diff(['eslint', 'stylelint'], $tools_remove) !== [];

  if (!$nodejs_lint) {
    remove_tokens_with_content('DEV_NODEJS_LINT');
  }

  $php_lint = array_diff(['phpcs', 'phpstan', 'rector', 'twigcs'], $tools_remove) !== [];

  if (!$php_lint && !$nodejs_lint && in_array('cspell', $tools_remove, TRUE)) {
    remove_tokens_with_content('DEV_LINT');
  }

  // '#;< DEV_NO_RELEASE_DRAFTER' marks the release steps that replace the
  // draft release of Release Drafter.
  if (!in_array('release_drafter', $tools_remove, TRUE)) {
    remove_tokens_with_content('DEV_NO_RELEASE_DRAFTER');
  }

  $languages = ['PHP' => $php_lint, 'JavaScript' => $nodejs_lint];
  replace_string_content(quality_tools_note(array_keys($languages)), quality_tools_note(array_keys(array_filter($languages))));

  remove_npm($tools_remove);
}

/**
 * Add the tools that go with the tools to remove.
 *
 * FunctionalJavascript tests run on PHPUnit, so removing PHPUnit removes them.
 *
 * @param array<string> $tools_remove
 *   The machine names of the tools to remove.
 *
 * @return array<string>
 *   The machine names, with the tools that go with them.
 */
function add_dependent_tools(array $tools_remove): array {
  if (in_array('phpunit', $tools_remove, TRUE) && !in_array('functional_javascript', $tools_remove, TRUE)) {
    $tools_remove[] = 'functional_javascript';
  }

  return $tools_remove;
}

/**
 * Render the 'AGENTS.md' note on the quality tools that run in the build.
 *
 * @param array<string> $languages
 *   The languages of the quality tools, such as 'PHP', in the order the note
 *   names them.
 *
 * @return string
 *   The note line with its line break, or an empty string for no languages.
 */
function quality_tools_note(array $languages): string {
  if ($languages === []) {
    return '';
  }

  return '- The ' . join_list($languages) . ' quality tools run from within the `build/` directory' . "\n";
}

/**
 * Define the removal footprint for each selectable development tool.
 *
 * A block removes whole lines, so text it can't remove, such as a line that
 * names the tool among other items, is rewritten instead. 'replacements' maps
 * the template text to the text without the tool.
 *
 * 'commands' lists the commands that the tool's blocks define in '.ahoy.yml'
 * and the 'Makefile', aliases included. '.claude/settings.json' holds no
 * blocks, so its permissions for these commands are removed by name.
 *
 * @return array<string, array{
 *   token: string,
 *   files: list<string>,
 *   dirs: list<string>,
 *   commands?: list<string>,
 *   replacements?: array<string, string>,
 *   }>
 *   Map of tool machine name to its removal specification.
 */
function tool_specs(): array {
  return [
    'phpcs' => [
      'token' => 'DEV_PHPCS',
      'files' => [],
      'dirs' => [],
    ],
    'phpstan' => [
      'token' => 'DEV_PHPSTAN',
      'files' => [],
      'dirs' => [],
      'commands' => ['phpstan-baseline'],
    ],
    'rector' => [
      'token' => 'DEV_RECTOR',
      'files' => [],
      'dirs' => [],
    ],
    'twigcs' => [
      'token' => 'DEV_TWIGCS',
      'files' => [],
      'dirs' => [],
    ],
    'sdc_devel' => [
      'token' => 'DEV_SDC',
      'files' => [],
      'dirs' => [],
      'commands' => ['lint-sdc'],
    ],
    'eslint' => [
      'token' => 'DEV_ESLINT',
      'files' => [],
      'dirs' => [],
    ],
    'stylelint' => [
      'token' => 'DEV_STYLELINT',
      'files' => [],
      'dirs' => [],
    ],
    'cspell' => [
      'token' => 'DEV_CSPELL',
      'files' => [],
      'dirs' => [],
    ],
    'jest' => [
      'token' => 'DEV_JEST',
      'files' => ['js/your_extension.test.js'],
      'dirs' => [],
      'commands' => ['test-javascript', 'test-js'],
    ],
    'phpunit' => [
      'token' => 'DEV_PHPUNIT',
      'files' => [],
      'dirs' => ['tests'],
      'commands' => ['test-unit', 'test-kernel', 'test-functional'],
    ],
    'functional_javascript' => [
      'token' => 'DEV_FUNCTIONAL_JAVASCRIPT',
      'files' => [],
      'dirs' => ['tests/src/FunctionalJavascript'],
      'commands' => ['test-functional-javascript', 'browser-start', 'browser-stop'],
      'replacements' => [
        'XDebug state, WebDriver port, build directory' => 'XDebug state, build directory',
        'PHPUnit tests (Unit/, FunctionalJavascript/)' => 'PHPUnit tests (Unit/)',
        ', plus a FunctionalJavascript smoke test example with the theme installed as the default theme' => '',
        ' and the browser that the FunctionalJavascript tests use,' => '',
        // The export opens a backslash-continued recipe line in the 'Makefile',
        // so a closing marker after it would join the shell command.
        "\t" . 'export WEBDRIVER_PORT="$$(vendor/bin/eddy-info webdriver-port)" && \\' . "\n" => '',
      ],
    ],
    'renovate' => [
      'token' => 'DEV_RENOVATE',
      'files' => ['renovate.json'],
      'dirs' => [],
    ],
    'audit' => [
      'token' => 'DEV_AUDIT',
      'files' => ['.github/workflows/audit.yml'],
      'dirs' => [],
    ],
    'release_drafter' => [
      'token' => 'DEV_RELEASE_DRAFTER',
      'files' => ['.github/workflows/draft-release-notes.yml', '.github/release-drafter.yml'],
      'dirs' => [],
    ],
    'assign_author' => [
      'token' => 'DEV_ASSIGN_AUTHOR',
      'files' => ['.github/workflows/assign-author.yml'],
      'dirs' => [],
    ],
    'pr_template' => [
      'token' => 'DEV_PR_TEMPLATE',
      'files' => ['.github/PULL_REQUEST_TEMPLATE.md'],
      'dirs' => [],
    ],
  ];
}

/**
 * Read a JSON file.
 *
 * @param string $file
 *   The file path.
 *
 * @return array<int|string, mixed>|null
 *   The decoded content, or NULL when the file is missing or holds no JSON
 *   object or array.
 */
function read_json_file(string $file): ?array {
  if (!file_exists($file)) {
    return NULL;
  }

  $raw = file_get_contents($file);

  if ($raw === FALSE) {
    // @codeCoverageIgnoreStart
    return NULL;
    // @codeCoverageIgnoreEnd
  }

  $content = json_decode($raw, TRUE, 512, JSON_THROW_ON_ERROR);

  return is_array($content) ? $content : NULL;
}

/**
 * Write a JSON file, indented with 4 spaces and ending with a new line.
 *
 * @param string $file
 *   The file path.
 * @param array<int|string, mixed> $content
 *   The content to encode.
 * @param bool $inline_lists
 *   Whether to write each list of scalars on 1 line, such as '["a", "b"]'.
 */
function write_json_file(string $file, array $content, bool $inline_lists = FALSE): void {
  $encoded = json_encode($content, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

  if ($inline_lists) {
    $encoded = inline_json_lists($encoded);
  }

  if (file_put_contents($file, $encoded . "\n") === FALSE) {
    // @codeCoverageIgnoreStart
    throw new \RuntimeException('Unable to write ' . $file . '.');
    // @codeCoverageIgnoreEnd
  }
}

/**
 * Put each list of scalars in pretty-printed JSON on 1 line.
 *
 * A list that holds an object or another list stays expanded. 'json_encode()'
 * escapes the new lines inside strings, so each item of an expanded list is
 * 1 line.
 *
 * @param string $json
 *   The JSON, as 'JSON_PRETTY_PRINT' encodes it.
 *
 * @return string
 *   The JSON with each list of scalars on 1 line, such as '["a", "b"]'.
 */
function inline_json_lists(string $json): string {
  $scalar = '"(?:[^"\\\\]|\\\\.)*"|-?\d[\d.eE+-]*|true|false|null';

  return preg_replace_callback('/\[\n((?: +(?:' . $scalar . '),?\n)+) *\]/', static function (array $matches) use ($scalar): string {
    preg_match_all('/^ +(' . $scalar . '),?$/m', $matches[1], $items);

    return '[' . implode(', ', $items[1]) . ']';
  }, $json) ?? $json;
}

/**
 * Read the template version from 'git describe' output.
 *
 * @param string $describe
 *   The output, such as '5.0.0' or '5.0.0-3-g1a2b3c4'.
 *
 * @return string|null
 *   The version, or NULL when the value is not 'git describe' output, such as
 *   an unexpanded placeholder or an empty string.
 */
function template_version(string $describe): ?string {
  return preg_match('/^[\w.+-]+$/', $describe) === 1 ? $describe : NULL;
}

/**
 * Build the URL of the GitHub archive of a template version.
 *
 * A commit after a tag has no tag of its own, so its archive is named after
 * the commit.
 *
 * @param string|null $version
 *   The version, such as '5.0.0' or '5.0.0-3-g1a2b3c4', or NULL for the
 *   default branch.
 *
 * @return string
 *   The URL of the '.tar.gz' archive.
 */
function template_archive_url(?string $version): string {
  $ref = $version ?? 'main';

  if (preg_match('/-\d+-g([0-9a-f]+)$/', $ref, $matches) === 1) {
    $ref = $matches[1];
  }

  return 'https://github.com/drevops/eddy/archive/' . $ref . '.tar.gz';
}

/**
 * Resolve the template archive to download and its checksum.
 *
 * 'INSTALL_TEMPLATE_ARCHIVE' takes precedence, with the checksum from
 * 'INSTALL_TEMPLATE_ARCHIVE_SHA256'. Otherwise a stamped URL comes with its
 * stamped checksum, and the GitHub archive of the version comes with none.
 *
 * @param string|null $version
 *   The template version, or NULL for the default branch.
 * @param string $url
 *   The stamped archive URL, or its placeholder.
 * @param string $sha256
 *   The stamped checksum, or its placeholder.
 *
 * @return array{string, string|null}
 *   The URL or the path of the archive, and its SHA-256 checksum, or NULL
 *   when no checksum is known.
 *
 * @throws \Exception
 *   When a checksum is not a SHA-256 checksum, or a stamped URL comes without
 *   one.
 */
function template_archive(?string $version, string $url, string $sha256): array {
  $override = (string) getenv('INSTALL_TEMPLATE_ARCHIVE');

  if ($override !== '') {
    $override_sha256 = (string) getenv('INSTALL_TEMPLATE_ARCHIVE_SHA256');
    $override_sha256 = $override_sha256 === '' ? NULL : template_archive_sha256($override_sha256, 'INSTALL_TEMPLATE_ARCHIVE_SHA256');

    return [$override, $override_sha256];
  }

  // An unstamped value keeps its '__' placeholder.
  if (str_starts_with($url, '__')) {
    return [template_archive_url($version), NULL];
  }

  return [$url, template_archive_sha256($sha256, 'The checksum of ' . $url)];
}

/**
 * Validate a SHA-256 checksum.
 *
 * @param string $sha256
 *   The checksum, in either case.
 * @param string $source
 *   What the checksum came from, for the error message.
 *
 * @return string
 *   The checksum in lowercase.
 *
 * @throws \Exception
 *   When the value is not 64 hexadecimal digits.
 */
function template_archive_sha256(string $sha256, string $source): string {
  if (preg_match('/^[0-9a-fA-F]{64}$/D', $sha256) !== 1) {
    throw new \Exception(sprintf('%s is not a SHA-256 checksum: "%s".', $source, $sha256));
  }

  return strtolower($sha256);
}

/**
 * List the entries of a directory that make it non-empty for the installer.
 *
 * The installer, the files in 'RELEASE_CHECKSUM_FILES' and hidden entries,
 * such as '.git', do not count: git, the operating system and editors add
 * hidden entries to a new directory.
 *
 * @param string $dir
 *   The directory.
 * @param string $installer
 *   The path of the installer.
 *
 * @return array<int, string>
 *   The names of the entries, sorted, or an empty array when the directory
 *   counts as empty.
 */
function directory_entries(string $dir, string $installer): array {
  $entries = [];

  foreach (scandir($dir) ?: [] as $entry) {
    $path = $dir . DIRECTORY_SEPARATOR . $entry;

    if (str_starts_with($entry, '.') || (in_array($entry, RELEASE_CHECKSUM_FILES, TRUE) && is_file($path))) {
      continue;
    }

    if (realpath($path) !== realpath($installer)) {
      $entries[] = $entry;
    }
  }

  return $entries;
}

/**
 * Install the template of the installer's version into an empty directory.
 *
 * The installer of the downloaded template asks the questions, so the template
 * and the code that rewrites it come from the same version. When the download
 * or the installer fails, or the installer is cancelled, the directory gets
 * back the entries and the installer it held before the download.
 *
 * @param string $dir
 *   The directory.
 * @param string $installer
 *   The path of the running installer.
 * @param array<int, string> $args
 *   The arguments for the installer of the template.
 *
 * @return int
 *   The exit code: 1 when the download fails or does not match its checksum,
 *   or the exit code of the installer of the template.
 *
 * @throws \Exception
 *   When the template holds no installer, or the download fails with an error
 *   that the download step does not draw.
 */
function install_from_archive(string $dir, string $installer, array $args): int {
  $version = template_version(TEMPLATE_VERSION);
  [$archive, $sha256] = template_archive($version, TEMPLATE_ARCHIVE_URL, TEMPLATE_ARCHIVE_SHA256);

  $flow = Prompty::flow();

  if ($sha256 === NULL) {
    $flow->note(sprintf('No SHA-256 checksum is known for %s, so the template is not verified.', $archive), 'warning');
  }

  $download = static function () use ($archive, $dir, $sha256): bool {
    download_template($archive, $dir, $sha256);

    return TRUE;
  };

  $flow->task('download', sprintf('Downloading Eddy %s', $version ?? 'development'), $download, success: 'Downloaded from ' . $archive);

  $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
  $is_installer_in_dir = realpath(dirname($installer)) === realpath($dir);
  // The installer of the template rewrites every file in the directory, this
  // copy included.
  $installer_content = $is_installer_in_dir ? (string) file_get_contents($installer) : NULL;

  // An empty directory takes the download path again on the next run, so a
  // run that fails at any point restores it.
  try {
    $flow->run(intro: 'Eddy - Drupal extension scaffold', failed: 'Failed.');
    $exit_code = run_installer($dir, $args, dirname((string) realpath($installer)) === realpath($dir) ? basename($installer) : '');
  }
  catch (\Exception $exception) {
    restore_directory($dir, $entries, $installer, $installer_content);

    if (!Prompty::isDrawn($exception)) {
      throw $exception;
    }

    return 1;
  }

  if ($exit_code !== 0) {
    restore_directory($dir, $entries, $installer, $installer_content);

    return $exit_code;
  }

  // The checksums describe this installer, which goes with them.
  foreach (RELEASE_CHECKSUM_FILES as $file) {
    if (is_file($dir . DIRECTORY_SEPARATOR . $file)) {
      unlink($dir . DIRECTORY_SEPARATOR . $file);
    }
  }

  if ($is_installer_in_dir) {
    unlink($installer);
  }

  write_release_notes($dir, $version);

  return 0;
}

/**
 * Write the notes of a release into a project.
 *
 * The notes list the tasks of a project that updates to the release, and the
 * update skill reads them from '.artifacts/eddy-release-notes.md'. A
 * development version has no release, and a failed request writes nothing.
 *
 * @param string $dir
 *   The directory of the project.
 * @param string|null $version
 *   The template version, or NULL for the default branch.
 *
 * @return bool
 *   TRUE when the notes were written.
 */
function write_release_notes(string $dir, ?string $version): bool {
  if ($version === NULL || preg_match('/-\d+-g[0-9a-f]+$/', $version) === 1) {
    return FALSE;
  }

  $response = github_request('GET', 'repos/drevops/eddy/releases/tags/' . rawurlencode($version));
  $notes = is_array($response['body']) ? ($response['body']['body'] ?? NULL) : NULL;

  if ($response['status'] !== 200 || !is_string($notes)) {
    return FALSE;
  }

  $artifacts = $dir . DIRECTORY_SEPARATOR . '.artifacts';

  if (!is_dir($artifacts) && !mkdir($artifacts, 0755, TRUE)) {
    return FALSE;
  }

  $content = sprintf("# Eddy %s\n\n%s\n", $version, rtrim(str_replace("\r\n", "\n", $notes)));

  return file_put_contents($artifacts . DIRECTORY_SEPARATOR . 'eddy-release-notes.md', $content) !== FALSE;
}

/**
 * Remove what a run added to a directory, and write the installer back.
 *
 * Only top-level entries are compared, so a file added inside a directory that
 * was already there stays.
 *
 * @param string $dir
 *   The directory.
 * @param array<int, string> $entries
 *   The names of the entries the directory held before the run.
 * @param string $installer
 *   The path of the installer.
 * @param string|null $installer_content
 *   The content of the installer before the run, or NULL to leave it as it is.
 */
function restore_directory(string $dir, array $entries, string $installer, ?string $installer_content): void {
  foreach (array_diff(scandir($dir) ?: [], ['.', '..'], $entries) as $entry) {
    $path = $dir . DIRECTORY_SEPARATOR . $entry;
    is_dir($path) ? remove_dir($path) : remove_link_or_file($path);
  }

  if ($installer_content !== NULL && (!is_file($installer) || file_get_contents($installer) !== $installer_content)) {
    file_put_contents($installer, $installer_content);
  }
}

/**
 * Download a template archive and extract it into a directory.
 *
 * The archive holds the template in 1 top-level directory, as GitHub builds
 * it, and the extraction strips that directory. The template is extracted
 * into a staging directory first, so a failed extraction leaves the directory
 * as it was.
 *
 * @param string $archive
 *   The URL or the path of the '.tar.gz' archive.
 * @param string $dir
 *   The directory.
 * @param string|null $sha256
 *   The SHA-256 checksum the archive must match, in lowercase, or NULL to
 *   skip the check.
 *
 * @throws \Exception
 *   When the archive cannot be downloaded, does not match the checksum or
 *   cannot be extracted.
 */
function download_template(string $archive, string $dir, ?string $sha256 = NULL): void {
  error_clear_last();
  $content = @file_get_contents($archive);

  if ($content === FALSE) {
    $reason = (string) preg_replace('/^file_get_contents\(.*?\): /', '', error_get_last()['message'] ?? '');

    throw new \Exception(rtrim(sprintf('Unable to download the template from %s. %s', $archive, $reason)));
  }

  $actual = hash('sha256', $content);

  if ($sha256 !== NULL && $actual !== $sha256) {
    throw new \Exception(sprintf('The template from %s does not match its SHA-256 checksum: expected %s, got %s.', $archive, $sha256, $actual));
  }

  // Hidden paths keep the directory empty for the next run when this run
  // stops before they are removed.
  $file = $dir . DIRECTORY_SEPARATOR . '.eddy-template.tar.gz';
  $staging = $dir . DIRECTORY_SEPARATOR . '.eddy-template';
  file_put_contents($file, $content);
  remove_dir($staging);
  mkdir($staging);

  $output = [];
  $exit_code = 0;
  // GNU tar, such as the one in Git for Windows, reads a drive letter in the
  // archive path as a remote host, so the paths are relative to the directory.
  $cwd = (string) getcwd();
  chdir($dir);
  exec(sprintf('tar -xzf %s --strip-components=1 -C %s 2>&1', escapeshellarg(basename($file)), escapeshellarg(basename($staging))), $output, $exit_code);
  chdir($cwd);
  unlink($file);

  if ($exit_code !== 0) {
    remove_dir($staging);

    throw new \Exception(sprintf('Unable to extract the template from %s: %s', $archive, implode("\n", $output)));
  }

  move_entries($staging, $dir);
  rmdir($staging);
}

/**
 * Move the entries of a directory into another directory.
 *
 * A directory in both is merged, the way 'tar' extracts into an existing
 * directory, and any other entry replaces the entry of the same name.
 *
 * @param string $src
 *   The directory to move the entries from.
 * @param string $dst
 *   The directory to move the entries into.
 */
function move_entries(string $src, string $dst): void {
  foreach (array_diff(scandir($src) ?: [], ['.', '..']) as $entry) {
    $from = $src . DIRECTORY_SEPARATOR . $entry;
    $to = $dst . DIRECTORY_SEPARATOR . $entry;

    if (is_dir($from) && !is_link($from) && is_dir($to) && !is_link($to)) {
      move_entries($from, $to);
      rmdir($from);

      continue;
    }

    // Windows refuses to replace a file that a process holds open, such as
    // the running installer, but lets it be written to.
    if (!@rename($from, $to)) {
      if (!copy($from, $to)) {
        throw new \Exception(sprintf('Unable to move %s to %s.', $from, $to));
      }

      unlink($from);
    }
  }
}

/**
 * Run the installer of a template in its directory.
 *
 * The installer gets the terminal, the environment and the arguments of this
 * process, so it reads the same answers. 'INSTALL_DOWNLOADED' set to '1'
 * tells it that this process has drawn the intro.
 *
 * @param string $dir
 *   The template directory.
 * @param array<int, string> $args
 *   The arguments for the installer.
 * @param string $bootstrap
 *   The path of the downloaded installer that runs this one, relative to the
 *   template directory, or an empty string for none. 'INSTALL_BOOTSTRAP'
 *   carries it, so a first commit leaves it out.
 *
 * @return int
 *   The exit code of the installer.
 *
 * @throws \Exception
 *   When the directory holds no installer.
 */
function run_installer(string $dir, array $args, string $bootstrap = ''): int {
  if (!is_file($dir . DIRECTORY_SEPARATOR . TEMPLATE_INSTALLER)) {
    throw new \Exception(sprintf('The template in %s holds no %s.', $dir, TEMPLATE_INSTALLER));
  }

  // An 'env' array for 'proc_open()' drops the variables set to an empty
  // string, which are answers too, so the installer inherits the environment.
  $downloaded = getenv('INSTALL_DOWNLOADED');
  $previous_bootstrap = getenv('INSTALL_BOOTSTRAP');
  putenv('INSTALL_DOWNLOADED=1');
  putenv($bootstrap === '' ? 'INSTALL_BOOTSTRAP' : 'INSTALL_BOOTSTRAP=' . $bootstrap);

  // 'echo' writes past the STDOUT and STDERR streams, which stay at position
  // 0, and proc_open() moves the offset of a file to that position. A child
  // writing to a redirected file would overwrite the output written so far.
  @fseek(STDOUT, 0, SEEK_END);
  @fseek(STDERR, 0, SEEK_END);

  $process = proc_open([PHP_BINARY, TEMPLATE_INSTALLER, ...$args], [STDIN, STDOUT, STDERR], $pipes, $dir);
  putenv($downloaded === FALSE ? 'INSTALL_DOWNLOADED' : 'INSTALL_DOWNLOADED=' . $downloaded);
  putenv($previous_bootstrap === FALSE ? 'INSTALL_BOOTSTRAP' : 'INSTALL_BOOTSTRAP=' . $previous_bootstrap);

  if ($process === FALSE) {
    // @codeCoverageIgnoreStart
    throw new \Exception('Unable to run the installer of the template.');
    // @codeCoverageIgnoreEnd
  }

  return proc_close($process);
}

/**
 * Remove the npm steps when no selected tool runs on npm.
 *
 * Without any tool from 'npm_tools()' nothing runs npm, so the '#;< DEV_NPM'
 * blocks go, and the 'DEBUG' note in 'AGENTS.md' stops naming npm.
 *
 * @param array<string> $tools_remove
 *   The machine names of the tools to remove.
 */
function remove_npm(array $tools_remove): void {
  if (array_diff(npm_tools(), $tools_remove) !== []) {
    return;
  }

  remove_tokens_with_content('DEV_NPM');
  replace_string_content('(Composer, npm, Drush)', '(Composer, Drush)');
}

/**
 * Set the top-level 'automerge' of 'renovate.json'.
 *
 * Each list of scalars stays on 1 line, as the template writes it, so the
 * file changes only on the 'automerge' line.
 *
 * @param bool $automerge
 *   Whether Renovate merges its updates automatically.
 */
function set_renovate_automerge(bool $automerge): void {
  $file = 'renovate.json';
  $config = read_json_file($file);

  if ($config === NULL || ($config['automerge'] ?? NULL) === $automerge) {
    return;
  }

  $config['automerge'] = $automerge;

  write_json_file($file, $config, inline_lists: TRUE);
}

/**
 * Remove the configuration of a Renovate manager from 'renovate.json'.
 *
 * The manager goes from 'enabledManagers' and from the 'matchManagers' of
 * each package rule, and a rule left with no manager goes with it. A custom
 * manager, such as 'custom.regex', also takes the 'customManagers' entries
 * of its type, and the key goes once it's empty.
 *
 * The 'lockFileMaintenance' block goes once every manager left has no lock
 * file. An empty or missing 'enabledManagers' enables every manager, so the
 * block stays then.
 *
 * Each list of scalars stays on 1 line, as the template writes it, so the
 * file changes only where the manager goes.
 *
 * @param string $manager
 *   The manager, such as 'npm'.
 */
function remove_renovate_manager(string $manager): void {
  $file = 'renovate.json';
  $config = read_json_file($file);

  if ($config === NULL) {
    return;
  }

  $managers_without_lock_file = ['custom.regex', 'devcontainer', 'dockerfile', 'github-actions'];
  $without_manager = static fn(array $managers): array => array_values(array_filter($managers, static fn(mixed $item): bool => $item !== $manager));
  $updated = $config;

  if (is_array($updated['enabledManagers'] ?? NULL)) {
    $updated['enabledManagers'] = $without_manager($updated['enabledManagers']);
  }

  if (str_starts_with($manager, 'custom.') && is_array($updated['customManagers'] ?? NULL)) {
    $type = substr($manager, strlen('custom.'));
    $updated['customManagers'] = array_values(array_filter($updated['customManagers'], static fn(mixed $custom): bool => !is_array($custom) || ($custom['customType'] ?? NULL) !== $type));

    if ($updated['customManagers'] === []) {
      unset($updated['customManagers']);
    }
  }

  if (is_array($updated['packageRules'] ?? NULL)) {
    $rules = [];

    foreach ($updated['packageRules'] as $rule) {
      if (is_array($rule) && is_array($rule['matchManagers'] ?? NULL) && in_array($manager, $rule['matchManagers'], TRUE)) {
        $rule['matchManagers'] = $without_manager($rule['matchManagers']);

        if ($rule['matchManagers'] === []) {
          continue;
        }
      }

      $rules[] = $rule;
    }

    $updated['packageRules'] = $rules;
  }

  $managers = is_array($updated['enabledManagers'] ?? NULL) ? $updated['enabledManagers'] : [];
  $managers_with_lock_file = array_filter($managers, static fn(mixed $manager): bool => !in_array($manager, $managers_without_lock_file, TRUE));

  if ($managers !== [] && $managers_with_lock_file === []) {
    unset($updated['lockFileMaintenance']);
  }

  if ($updated === $config) {
    return;
  }

  write_json_file($file, $updated, inline_lists: TRUE);
}

/**
 * List the tools that run on npm.
 *
 * @return list<string>
 *   The machine names of the tools.
 */
function npm_tools(): array {
  return ['eslint', 'stylelint', 'cspell', 'jest'];
}

/**
 * Convert a string to a specific format.
 *
 * @param string $input
 *   The input string to convert.
 * @param string $type
 *   The conversion type.
 *
 * @return string
 *   The converted string.
 */
function convert_string(string $input, string $type): string {
  return match ($type) {
    'file_name', 'route_path', 'deployment_id', 'function_name', 'ui_id', 'cli_command' => strtolower(str_replace(' ', '_', $input)),
    'domain_name', 'package_namespace' => str_replace('-', '', strtolower(str_replace(' ', '_', $input))),
    'namespace', 'class_name' => implode('', array_map(ucfirst(...), array_map(strtolower(...), preg_split('/[-_ ]+/', $input, -1, PREG_SPLIT_NO_EMPTY) ?: []))),
    'package_name' => strtolower(str_replace(' ', '-', $input)),
    'log_entry', 'code_comment_title' => $input,
    default => throw new \InvalidArgumentException('Invalid conversion type: ' . $type),
  };
}

/**
 * Replace string content in all project files recursively.
 *
 * @param string $needle
 *   The string to search for.
 * @param string $replacement
 *   The replacement string.
 */
function replace_string_content(string $needle, string $replacement): void {
  foreach (get_files() as $file) {
    $content = file_get_contents($file);

    if ($content === FALSE) {
      // @codeCoverageIgnoreStart
      continue;
      // @codeCoverageIgnoreEnd
    }

    if (!str_contains($content, $needle)) {
      continue;
    }

    file_put_contents($file, str_replace($needle, $replacement, $content));
  }
}

/**
 * Remove lines starting with the given token from all project files.
 *
 * @param string $token
 *   The token to match at the start of lines.
 */
function remove_string_content(string $token): void {
  foreach (get_files() as $file) {
    $content = file_get_contents($file);

    if ($content === FALSE) {
      // @codeCoverageIgnoreStart
      continue;
      // @codeCoverageIgnoreEnd
    }

    if (!str_contains($content, $token)) {
      continue;
    }

    $lines = explode("\n", $content);
    $removed = array_map(static fn(string $line): bool => str_starts_with($line, $token), $lines);
    file_put_contents($file, implode("\n", remove_lines($lines, $removed)));
  }
}

/**
 * Remove blocks between token markers from project files.
 *
 * Removes all content between lines containing "#;< TOKEN" and "#;> TOKEN"
 * markers, inclusive. 'get_files()' lists the files it walks.
 *
 * @param string $token
 *   The token name used in the markers.
 */
function remove_tokens_with_content(string $token): void {
  $start_marker = '#;< ' . $token;
  $end_marker = '#;> ' . $token;

  foreach (get_files() as $file) {
    $content = file_get_contents($file);

    if ($content === FALSE) {
      // @codeCoverageIgnoreStart
      continue;
      // @codeCoverageIgnoreEnd
    }

    if (!str_contains($content, $end_marker)) {
      continue;
    }

    $lines = explode("\n", $content);
    $removed = [];
    $inside = FALSE;

    foreach ($lines as $line) {
      if (str_contains($line, $start_marker)) {
        $inside = TRUE;
        $removed[] = TRUE;
        continue;
      }

      if (str_contains($line, $end_marker)) {
        $inside = FALSE;
        $removed[] = TRUE;
        continue;
      }

      $removed[] = $inside;
    }

    file_put_contents($file, implode("\n", remove_lines($lines, $removed)));
  }
}

/**
 * Remove lines without leaving a run of blank lines behind.
 *
 * A removal between 2 blank lines keeps only 1 of them, and a removal at the
 * start or the end of the content keeps no blank line there. A removed block
 * with a blank line on each side leaves a single one.
 *
 * @param array<int, string> $lines
 *   The lines.
 * @param array<int, bool> $removed
 *   Whether each line goes, keyed like the lines.
 *
 * @return array<int, string>
 *   The lines that stay.
 */
function remove_lines(array $lines, array $removed): array {
  $kept = [];
  // The start of the content counts as a blank line.
  $after_blank = TRUE;
  $after_removal = FALSE;

  foreach ($lines as $index => $line) {
    if ($removed[$index] ?? FALSE) {
      $after_removal = TRUE;
      continue;
    }

    $blank = trim($line) === '';

    if (!$after_removal || !$blank || !$after_blank) {
      $kept[] = $line;
      $after_blank = $blank;
    }

    $after_removal = FALSE;
  }

  return $kept;
}

/**
 * Uncomment every line in a file that starts with "# " and the given string.
 *
 * @param string $file
 *   The file to modify.
 * @param string $start_string
 *   The string that follows "# " at the start of the line.
 */
function uncomment_line(string $file, string $start_string): void {
  if (!file_exists($file)) {
    return;
  }

  $content = file_get_contents($file);

  if ($content === FALSE) {
    // @codeCoverageIgnoreStart
    return;
    // @codeCoverageIgnoreEnd
  }

  $prefix = '# ' . $start_string;
  $lines = explode("\n", $content);

  foreach ($lines as &$line) {
    if (str_starts_with($line, $prefix)) {
      $line = substr($line, 2);
    }
  }

  unset($line);
  file_put_contents($file, implode("\n", $lines));
}

/**
 * Remove all lines containing special comment markers from project files.
 *
 * 'get_files()' lists the files it walks.
 */
function remove_special_comments(): void {
  foreach (get_files() as $file) {
    $content = file_get_contents($file);

    if ($content === FALSE) {
      // @codeCoverageIgnoreStart
      continue;
      // @codeCoverageIgnoreEnd
    }

    if (!str_contains($content, '#;')) {
      continue;
    }

    $lines = explode("\n", $content);
    $removed = array_map(static fn(string $line): bool => str_contains($line, '#;'), $lines);
    file_put_contents($file, implode("\n", remove_lines($lines, $removed)));
  }
}

/**
 * Get all non-binary template files in the project.
 *
 * A path that 'is_template_path()' rejects is skipped, and so is everything
 * inside a rejected directory.
 *
 * @return array<string>
 *   Array of file paths.
 */
function get_files(): array {
  $root = (string) getcwd();
  $gitignore = $root . '/.gitignore';
  $rules = is_file($gitignore) ? gitignore_rules((string) file_get_contents($gitignore)) : [];

  $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS);
  $filter = new \RecursiveCallbackFilterIterator($directory, static function (\SplFileInfo $current) use ($root, $rules): bool {
    $path = substr($current->getPathname(), strlen($root) + 1);

    return is_template_path($path, $current->isDir(), $rules);
  });
  $iterator = new \RecursiveIteratorIterator($filter);

  $files = [];

  /** @var \SplFileInfo $item */
  foreach ($iterator as $item) {
    if ($item->isFile() && !is_binary_file($item->getPathname())) {
      $files[] = $item->getPathname();
    }
  }

  return $files;
}

/**
 * List the paths that only the template has.
 *
 * No generated project keeps them. A path is relative to the project root and
 * may hold a '*' wildcard. It matches a file or a directory of that name, as
 * an 'export-ignore' pattern in '.gitattributes' does.
 *
 * @return list<string>
 *   The paths.
 */
function scaffold_paths(): array {
  return [
    '.eddy',
    '.github/CODEOWNERS',
    '.github/workflows/eddy-*.yml',
    'RELEASING.md',
    'SECURITY.md',
    'logo.svg',
  ];
}

/**
 * Check whether a project path belongs to the template.
 *
 * The '.git', '.idea', '.chromedriver', 'vendor' and 'node_modules'
 * directories do not, at any depth. Neither does a path of
 * 'scaffold_paths()', since no project keeps it, nor anything in '.claude'
 * except 'settings.json', nor any path that the '.gitignore' rules ignore.
 *
 * @param string $path
 *   The path, relative to the project root and separated with '/'.
 * @param bool $is_dir
 *   Whether the path is a directory.
 * @param list<array{regex: string, negate: bool, dir_only: bool}> $rules
 *   The rules of the project root '.gitignore'.
 *
 * @return bool
 *   TRUE when the path belongs to the template, FALSE otherwise.
 */
function is_template_path(string $path, bool $is_dir, array $rules): bool {
  if ($is_dir && in_array(basename($path), ['.git', '.idea', '.chromedriver', 'vendor', 'node_modules'], TRUE)) {
    return FALSE;
  }

  foreach (scaffold_paths() as $pattern) {
    if (preg_match('#^' . gitignore_glob_regex($pattern) . '$#', $path) === 1) {
      return FALSE;
    }
  }

  // A project keeps local settings and skills in '.claude' too.
  if (str_starts_with($path, '.claude/') && $path !== '.claude/settings.json') {
    return FALSE;
  }

  return !is_gitignored($path, $is_dir, $rules);
}

/**
 * Parse '.gitignore' content into rules.
 *
 * Handles comments, blank lines, backslash escapes, trailing spaces, '!'
 * negation, anchoring and directory-only patterns. 'gitignore_glob_regex()'
 * converts the wildcards.
 *
 * @param string $content
 *   The '.gitignore' content.
 *
 * @return list<array{regex: string, negate: bool, dir_only: bool}>
 *   The rules in file order, each with a regular expression that matches a
 *   whole path relative to the '.gitignore' directory.
 */
function gitignore_rules(string $content): array {
  $rules = [];

  foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
    // A trailing space belongs to the pattern only when it is escaped.
    $line = preg_replace('/(?<!\\\\) +$/', '', $line) ?? $line;

    if ($line === '' || str_starts_with($line, '#')) {
      continue;
    }

    $negate = str_starts_with($line, '!');
    $pattern = $negate ? substr($line, 1) : $line;
    $dir_only = str_ends_with($pattern, '/');
    $pattern = rtrim($pattern, '/');

    if ($pattern === '') {
      continue;
    }

    // A pattern without a '/' matches a name at any depth.
    $depth = str_contains($pattern, '/') ? '' : '(?:.*/)?';
    $regex = '#\A' . $depth . gitignore_glob_regex(ltrim($pattern, '/')) . '\z#s';
    $rules[] = ['regex' => $regex, 'negate' => $negate, 'dir_only' => $dir_only];
  }

  return $rules;
}

/**
 * Convert a '.gitignore' glob into the body of a regular expression.
 *
 * '*', '?' and a bracket expression, such as '[a-z]' or '[!0-9]', match
 * within 1 path segment. A '**' segment matches 0 or more directories, or
 * everything inside a directory when it ends the glob. A backslash makes the
 * next character literal.
 *
 * @param string $glob
 *   The glob, without a leading or trailing '/'.
 *
 * @return string
 *   The body of a regular expression delimited with '#'.
 */
function gitignore_glob_regex(string $glob): string {
  $regex = '';
  $length = strlen($glob);

  for ($i = 0; $i < $length; $i++) {
    $char = $glob[$i];
    $segment_start = $i === 0 || $glob[$i - 1] === '/';

    if ($char === '\\' && $i + 1 < $length) {
      $regex .= preg_quote($glob[++$i], '#');
    }
    elseif ($segment_start && substr($glob, $i, 3) === '**/') {
      $regex .= '(?:.*/)?';
      $i += 2;
    }
    elseif ($segment_start && substr($glob, $i) === '**') {
      $regex .= '.+';
      $i++;
    }
    elseif ($char === '*') {
      $regex .= '[^/]*';
    }
    elseif ($char === '?') {
      $regex .= '[^/]';
    }
    elseif ($char === '[' && preg_match('/\G\[([!^]?)(\]?(?:\[:[a-z]+:\]|\\\\.|[^\]\\\\])*)\]/', $glob, $match, 0, $i) === 1) {
      $regex .= '[' . ($match[1] === '' ? '' : '^/') . gitignore_class_members($match[2]) . ']';
      $i += strlen($match[0]) - 1;
    }
    else {
      $regex .= preg_quote($char, '#');
    }
  }

  return $regex;
}

/**
 * Convert the members of a '.gitignore' bracket expression.
 *
 * A POSIX class, such as '[:digit:]', and a '-' range stay as written. Any
 * other character is literal, with or without a backslash.
 *
 * @param string $members
 *   The members, without the brackets and the '!' or '^' negation.
 *
 * @return string
 *   The members of a regular expression character class.
 */
function gitignore_class_members(string $members): string {
  $class = '';
  $length = strlen($members);

  for ($i = 0; $i < $length; $i++) {
    $char = $members[$i];

    if ($char === '[' && preg_match('/\G\[:[a-z]+:\]/', $members, $match, 0, $i) === 1) {
      $class .= $match[0];
      $i += strlen($match[0]) - 1;
    }
    elseif ($char === '\\' && $i + 1 < $length) {
      $class .= preg_quote($members[++$i], '#');
    }
    else {
      $class .= $char === '-' ? '-' : preg_quote($char, '#');
    }
  }

  return $class;
}

/**
 * Check whether '.gitignore' rules ignore a path.
 *
 * The last rule that matches decides, so a '!' rule re-includes what an
 * earlier rule ignores. The path is checked alone: a walk skips the contents
 * of an ignored directory, the way git does.
 *
 * @param string $path
 *   The path, relative to the '.gitignore' directory and separated with '/'.
 * @param bool $is_dir
 *   Whether the path is a directory.
 * @param list<array{regex: string, negate: bool, dir_only: bool}> $rules
 *   The rules from 'gitignore_rules()'.
 *
 * @return bool
 *   TRUE when the rules ignore the path, FALSE otherwise.
 */
function is_gitignored(string $path, bool $is_dir, array $rules): bool {
  $ignored = FALSE;

  foreach ($rules as $rule) {
    if ($rule['dir_only'] && !$is_dir) {
      continue;
    }

    if (preg_match($rule['regex'], $path) === 1) {
      $ignored = !$rule['negate'];
    }
  }

  return $ignored;
}

/**
 * Check if a file is binary by looking for null bytes.
 *
 * @param string $file
 *   The file path to check.
 *
 * @return bool
 *   TRUE if the file is binary, FALSE otherwise.
 */
function is_binary_file(string $file): bool {
  $handle = fopen($file, 'rb');

  if ($handle === FALSE) {
    return TRUE;
  }

  $chunk = fread($handle, 8192);
  fclose($handle);

  if ($chunk === FALSE) {
    // @codeCoverageIgnoreStart
    return TRUE;
    // @codeCoverageIgnoreEnd
  }

  return str_contains($chunk, "\0");
}

/**
 * Get the path of the null device.
 *
 * @return string
 *   'NUL' on Windows, '/dev/null' elsewhere.
 */
function null_device(): string {
  return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
}

/**
 * Remove directory recursively with all files.
 *
 * @param string $dir
 *   Path to the directory to remove.
 * @param string|null $keep
 *   A file inside the directory to keep, along with the directories that
 *   hold it, or NULL to remove everything.
 */
function remove_dir(string $dir, ?string $keep = NULL): void {
  if (!is_dir($dir)) {
    return;
  }

  // The iterator lists the target of a link, so the link is removed instead.
  if (is_link($dir)) {
    remove_link_or_file($dir);

    return;
  }

  $kept = $keep === NULL ? FALSE : realpath($keep);

  // The iterator does not descend into a link to a directory.
  $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);

  /** @var \SplFileInfo $item */
  foreach ($items as $item) {
    $path = $item->getPathname();

    // A link resolves to its target, so only the kept path itself is spared.
    if ($kept !== FALSE && !$item->isLink() && is_path_within($kept, $path)) {
      continue;
    }

    $item->isDir() && !$item->isLink() ? rmdir($path) : remove_link_or_file($path);
  }

  if ($kept === FALSE || !is_path_within($kept, $dir)) {
    rmdir($dir);
  }
}

/**
 * Check whether a path is another path or lies below it.
 *
 * @param string $path
 *   The real path to check.
 * @param string $container
 *   The path of the file or the directory to check against.
 *
 * @return bool
 *   TRUE when the path is the container or lies below it.
 */
function is_path_within(string $path, string $container): bool {
  $real = realpath($container);

  return $real !== FALSE && ($path === $real || str_starts_with($path, $real . DIRECTORY_SEPARATOR));
}

/**
 * Remove a file or a link, without what the link points to.
 *
 * @param string $path
 *   The path of the file or the link.
 */
function remove_link_or_file(string $path): void {
  // Windows removes a link to a directory with 'rmdir()' only.
  PHP_OS_FAMILY === 'Windows' && is_link($path) && is_dir($path) ? rmdir($path) : unlink($path);
}

/**
 * Remove a file and each parent directory that the removal leaves empty.
 *
 * @param string $file
 *   The file path, relative to the current directory.
 */
function remove_file(string $file): void {
  @unlink($file);

  $dir = dirname($file);

  while ($dir !== '.' && is_dir($dir) && scandir($dir) === ['.', '..']) {
    rmdir($dir);
    $dir = dirname($dir);
  }
}

/**
 * Turn a reported error into an exception.
 *
 * Deprecations go to the PHP error handler, so a deprecation raised by a newer
 * PHP prints a notice and does not stop the run.
 *
 * @param int $severity
 *   The level of the error.
 * @param string $message
 *   The error message.
 * @param string $file
 *   The file the error was raised in.
 * @param int $line
 *   The line the error was raised on.
 *
 * @return bool
 *   FALSE for a deprecation or an error that 'error_reporting()' excludes.
 *
 * @throws \ErrorException
 *   For every other error.
 */
function handle_error(int $severity, string $message, string $file, int $line): bool {
  if ((error_reporting() & $severity) === 0 || in_array($severity, [E_DEPRECATED, E_USER_DEPRECATED], TRUE)) {
    return FALSE;
  }

  throw new \ErrorException($message, 0, $severity, $file, $line);
}

// Entrypoint.
//
// @codeCoverageIgnoreStart
ini_set('display_errors', 1);

if (PHP_SAPI !== 'cli' || !empty($_SERVER['REMOTE_ADDR'])) {
  die('This script can be only ran from the command line.');
}

// Allow to skip the script run.
if (getenv('SCRIPT_RUN_SKIP') != 1) {
  set_error_handler(handle_error(...));

  try {
    $argv = is_array($_SERVER['argv'] ?? NULL) ? array_filter($_SERVER['argv'], is_string(...)) : [];
    exit(main($argv));
  }
  catch (\ErrorException $exception) {
    print "\n" . 'RUNTIME ERROR: ' . $exception->getMessage() . "\n";
    exit($exception->getCode() === 0 ? 1 : $exception->getCode());
  }
  catch (\Exception $exception) {
    print "\n" . 'ERROR: ' . $exception->getMessage() . "\n";
    exit($exception->getCode() == 0 ? 1 : $exception->getCode());
  }
}
// @codeCoverageIgnoreEnd
