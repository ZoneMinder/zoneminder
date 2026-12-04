<?php
namespace ZM;
use Exception;
require_once('Object.php');
require_once('FilterTerm.php');
require_once('Monitor.php');

class Filter extends ZM_Object {
  protected static $setters = array('Query_json', 'Query', 'terms', 'sort_field', 'sort_asc', 'skip_locked', 'limit');
  protected static $table = 'Filters';
  protected static $attrTypes = null;
  protected static $opTypes = null;
  protected static $tags_opTypes = null;
  protected static $is_isnot_opTypes = null;
  protected static $archiveTypes = null;
  protected static $booleanValues = null;
  protected static $stateTypes = null;

  protected $Query;
  protected $Terms;
  protected $Query_json;
  protected $MonitorOptions;


  protected $defaults = array(
    'Id'              =>  null,
    'Name'            =>  '',
    'UserId'          =>  0,
    'ExecuteInterval' =>  60,
    'AutoExecute'     =>  0,
    'AutoExecuteCmd'  =>  '',
    'AutoEmail'       =>  0,
		'EmailTo'					=>	'',
		'EmailSubject'		=>	'',
		'EmailBody'				=>	'',
		'EmailFormat'			=>	'Individual',
    'EmailServer'     =>  '',
    'AutoDelete'      =>  0,
    'AutoArchive'     =>  0,
    'AutoUnarchive'   =>  0,
    'AutoVideo'       =>  0,
    'AutoUpload'      =>  0,
    'AutoMessage'     =>  0,
    'AutoMove'        =>  0,
    'AutoMoveTo'      =>  0,
    'AutoCopy'        =>  0,
    'AutoCopyTo'      =>  0,
    'AutoTag'         =>  0,
    'AutoTagId'       =>  0,
    'UpdateDiskSpace' =>  0,
    'Background'      =>  0,
    'Concurrent'      =>  0,
    'Query_json'      =>  '',
    'LockRows'        =>  0,
  );

  protected $_querystring;
  protected $_sql;
  protected $_hidden_fields;
  public $_pre_sql_conditions;
  public $_post_sql_conditions;
  public $availableTags = array();

  public function sql() {
    // Debug('$_Terms: '. $_Terms);
    // Debug('$_sql: ' . $_sql);
    // Debug('$this->_sql: ' . $this->_sql);
    if (!isset($this->_sql)) {
      $this->_sql = '';
      // Brackets of a skipped invalid term, so the rest of the expression stays balanced
      $pending_obr = 0;
      $pending_cnj = null;
      foreach ( $this->FilterTerms() as $term ) {
        // Error($term->valid());
        if ($term->valid()) {
          if ($pending_obr) {
            $term->obr = (int)$term->obr + $pending_obr;
            $term->cnj = $pending_cnj;
            $pending_obr = 0;
            $pending_cnj = null;
          }
          // Debug('$this->_sql: ' . $this->_sql);
          // Error($this-cnj);
          if (!$this->_sql) {
            if ($term->cnj) unset($term->cnj);
          } else {
            if (!$term->cnj) $term->cnj = 'and';
          }
          $this->_sql .= $term->sql();
        } else {
          // Debug('Term is not valid '.$term->to_string());
          $close = (int)$term->cbr;
          if ($term->obr) {
            if (!$pending_obr) $pending_cnj = $term->cnj;
            $pending_obr += (int)$term->obr;
          }
          $cancel = min($pending_obr, $close);
          $pending_obr -= $cancel;
          $close -= $cancel;
          if (!$pending_obr) $pending_cnj = null;
          if ($close and $this->_sql) $this->_sql = rtrim($this->_sql).str_repeat(')', $close).PHP_EOL;
        }
        // Debug('$term->_sql: ' . $term->_sql);
      } # end foreach term
    }
    // Debug('$this->_sql: ' . $this->_sql);
    return $this->_sql;
  }

  public function querystring($objectname='filter', $separator='&amp;') {
    if ( (! isset($this->_querystring)) or ( $separator != '&amp;' ) or ($objectname != 'filter') ) {
      $this->_querystring = '';
      foreach ( $this->FilterTerms() as $term ) {
        $this->_querystring .= $term->querystring($objectname, $separator);
      } # end foreach term
      $this->_querystring .= $separator.urlencode($objectname.'[Query][sort_asc]').'='.$this->sort_asc();
      $this->_querystring .= $separator.urlencode($objectname.'[Query][sort_field]').'='.$this->sort_field();
      if ($this->skip_locked())
        $this->_querystring .= $separator.urlencode($objectname.'[Query][skip_locked]').'='.$this->skip_locked();
      if ($this->limit())
        $this->_querystring .= $separator.urlencode($objectname.'[Query][limit]').'='.$this->limit();
      if ( $this->Id() ) {
        $this->_querystring .= $separator.$objectname.urlencode('[Id]').'='.$this->Id();
      }
    }
    return $this->_querystring;
  }

  public function hidden_fields() {
    if ( ! isset($this->_hidden_fields) ) {
      $this->_hidden_fields = '';
      foreach ( $this->FilterTerms() as $term ) {
        $this->_hidden_fields .= $term->hidden_fields();
      } # end foreach term
    }
    return $this->_hidden_fields;
  }

  public function pre_sql_conditions() {
    if ( ! isset($this->_pre_sql_conditions) ) {
      $this->_pre_sql_conditions = array();
      foreach ( $this->FilterTerms() as $term ) {
        // Invalid terms add no SQL, so must not count as a condition.
        if ( $term->is_pre_sql() and $term->valid() )
          $this->_pre_sql_conditions[] = $term;
      } # end foreach term
    }
    return $this->_pre_sql_conditions;
  }

  public function post_sql_conditions() {

    if ( ! isset($this->_post_sql_conditions) ) {
      $this->_post_sql_conditions = array();
      foreach ( $this->FilterTerms() as $term ) {
        // Invalid terms add no SQL, so must not count as a condition.
        if ( $term->is_post_sql() and $term->valid() )
          $this->_post_sql_conditions[] = $term;
      } # end foreach term
    }
    return $this->_post_sql_conditions;
  }

  public function FilterTerms() {
    if (!isset($this->Terms)) {
      $this->Terms = array();
      $_terms = $this->terms();
      if ($_terms) {
        for ($i=0; $i < count($_terms); $i++) {
          if (isset($_terms[$i])) {
            $term = new FilterTerm($this, $_terms[$i], $i);
            $this->Terms[] = $term;
          }
        } # end foreach term
      }
    }
    return $this->Terms;
  }

  public static function parse($new_filter, $querySep='&amp;') {
    $filter = new Filter();
    $filter->Query($new_filter['Query'] ?? []);
    return $filter;
  }

  // Accepts: empty string, a bare identifier, or a comma-separated list of
  // <Column> [IS [NOT] NULL] [ASC|DESC] expressions. Structural check only —
  // callers that know which columns are legal should additionally whitelist
  // them after a successful match.

  // Single source of truth for the sort grammar, shared by validation and
  // building. Each comma-separated part: <Column> [IS [NOT] NULL] [ASC|DESC].
  const SORT_PART_RE = '/^\s*([A-Za-z][A-Za-z0-9_]*)(\s+IS\s+(?:NOT\s+)?NULL)?(\s+(?:ASC|DESC))?\s*$/i';

  public static function isValidSortExpression($sf) {
    if ($sf === '' || $sf === null) return true;
    if (!is_string($sf)) return false;
    foreach (explode(',', $sf) as $part) {
      if (!preg_match(self::SORT_PART_RE, $part)) return false;
    }
    return true;
  }

  // Build a safe ORDER BY body (without the "ORDER BY" keyword) from a sort
  // spec. $order is the global default direction ('ASC'|'DESC') used for parts
  // that omit an explicit ASC/DESC. $resolve_column is callable($col): ?string
  // returning the column's SQL (e.g. 'E.Id', 'M.Name') or null if not allowed.
  // Returns '' if the spec is empty or any part is invalid/not allowed.
  public static function buildSortSql($sort, $order, $resolve_column) {
    if ($sort === '' || $sort === null) return '';
    // Defend the "safe" contract: only ASC/DESC may reach the SQL as a default
    // direction, regardless of what a caller passes.
    $order = strtoupper(trim($order));
    if ($order !== 'ASC' && $order !== 'DESC') return '';
    $out = array();
    foreach (explode(',', $sort) as $part) {
      if (!preg_match(self::SORT_PART_RE, $part, $m)) return '';
      $col_sql = call_user_func($resolve_column, $m[1]);
      if ($col_sql === null) return '';
      $null_expr = '';
      if (isset($m[2]) && trim($m[2]) !== '') {
        $null_expr = (stripos($m[2], 'NOT') !== false) ? ' IS NOT NULL' : ' IS NULL';
      }
      $dir = (isset($m[3]) && trim($m[3]) !== '') ? strtoupper(trim($m[3])) : $order;
      $out[] = $col_sql.$null_expr.' '.$dir;
    }
    return implode(', ', $out);
  }

  // The SQL for the filterdebug modal, laid out as ZoneMinder::Filter::Sql
  // builds it for zmfilter: the terms in one parenthesised group, then the
  // conditions the Auto* actions add, then the lock exclusion. Extra conditions
  // are ANDed on for a count that has to match a narrower list, such as the
  // Events list leaving out deleted monitors, without changing the SQL shown.
  public function debugSql($extra_conditions = array()) {
    $sql = 'SELECT E.*,M.Name AS MonitorName,M.DefaultScale FROM Monitors AS M INNER JOIN Events AS E ON (M.Id = E.MonitorId)';
    $conditions = array();
    $terms_sql = trim($this->sql());
    if ($terms_sql !== '') $conditions[] = '( '.$terms_sql.' )';

    $auto_terms = array();
    foreach (array(
      'AutoArchive'   => 'E.Archived = 0',
      'AutoUnarchive' => 'E.Archived = 1',
      'AutoVideo'     => 'E.Videoed = 0',
      'AutoUpload'    => 'E.Uploaded = 0',
      'AutoEmail'     => 'E.Emailed = 0',
      'AutoMessage'   => 'E.Messaged = 0',
      'AutoExecute'   => 'E.Executed = 0',
    ) as $field => $term) {
      if ($this->$field()) $auto_terms[] = $term;
    }
    // As ZoneMinder::Filter::Sql: the tag id only goes into the SQL as digits
    $tag_id = $this->AutoTagId();
    if ($this->AutoTag() and is_scalar($tag_id) and preg_match('/^\s*([1-9][0-9]*)\s*$/', (string)$tag_id, $m))
      $auto_terms[] = 'NOT EXISTS (SELECT 1 FROM Events_Tags AS ET WHERE ET.EventId=E.Id AND ET.TagId='.$m[1].')';
    if (count($auto_terms)) $conditions[] = '( '.implode(' or ', $auto_terms).' )';

    if ($this->LockRows() and $this->skip_locked())
      $conditions[] = 'NOT EXISTS (SELECT 1 FROM Events_Lock AS EL WHERE EL.EventId=E.Id AND EL.ExpiresAt>NOW())';

    foreach ((array)$extra_conditions as $condition) $conditions[] = $condition;

    if (count($conditions)) $sql .= "\n    WHERE ".implode("\n    AND ", $conditions);

    // Id and Name are columns of both Events and Monitors, so they have to be qualified.
    $order = self::buildSortSql($this->sort_field(), $this->sort_asc() ? 'ASC' : 'DESC', function($col) {
      if ($col == 'MonitorName') return 'M.Name';
      if ($col == 'Tags') return '(SELECT GROUP_CONCAT(Name) FROM Tags WHERE Id IN (SELECT TagId FROM Events_Tags WHERE Events_Tags.EventId=E.Id))';
      return 'E.'.$col;
    });
    if ($order !== '') $sql .= ' ORDER BY '.$order;
    if ($this->limit()) $sql .= ' LIMIT '.(int)$this->limit();
    return $sql;
  }

  # If no storage areas are specified in the terms, then return all
  public function get_StorageAreas() {
    $storage_ids = array();
    foreach ( $this->Terms as $term ) {
      if ( $term->attr == 'StorageId' ) {
        # TODO handle other operators like !=
        $storage_ids[] = $term->val;
      }
    }
    if ( count($storage_ids) ) {
      return Storage::find(array('Id'=>$storage_ids));
    } else {
      return Storage::find();
    }
  } # end function get_StorageAreas

  public function Query_json() {
    if ( func_num_args( ) ) {
      $json = func_get_arg(0);
      $this->{'Query_json'} = is_string($json) ? $json : '';
      $this->{'Query'} = empty($this->{'Query_json'}) ? [] : jsonDecode($this->{'Query_json'});
    }
    return $this->{'Query_json'};
  }

  public function Query() {
    if ( func_num_args( ) ) {
      $Query = func_get_arg(0);
      if ( is_array($Query) and isset($Query['terms']) and is_array($Query['terms']) ) {
        foreach ( $Query['terms'] as $k => $term ) {
          if ( is_array($term) and isset($term['val']) and is_array($term['val']) ) {
            $Query['terms'][$k]['val'] = self::list_val($term['val']);
          }
        }
      }
      $this->{'Query'} = $Query;
      $this->{'Query_json'} = empty($this->{'Query'}) ? '{}' : jsonEncode($this->{'Query'});
      # We have altered the query so need to reset all the calculated results.
      unset($this->_querystring);
      unset($this->_sql);
      unset($this->_hidden_fields);
      unset($this->_pre_sql_conditions);
      unset($this->_post_sql_conditions);
      unset($this->Terms);
    }
    if ( !property_exists($this, 'Query') ) {
      if ( property_exists($this, 'Query_json') and $this->{'Query_json'} ) {
        $this->{'Query'} = jsonDecode($this->{'Query_json'});
      } else {
        $this->{'Query'} = array();
      }
    } else {
      if ( !is_array($this->{'Query'}) ) {
        # Handle existence of both Query_json and Query in the row
        $this->{'Query'} = empty($this->{'Query_json'}) ? [] : jsonDecode($this->{'Query_json'});
      }
    }

    # Disable this. We will do this on SQL generation
    #if ($this->{'Query'} and isset($this->{'Query'}['terms']) and count($this->{'Query'}['terms'])) {
      ## Unset cnj on first term, so that there's no leading AND
      #unset($this->{'Query'}['terms'][0]['cnj']);
    #}
    return $this->{'Query'};
  }

  public static function find( $parameters = array(), $options = array() ) {
    return ZM_Object::_find(self::class, $parameters, $options);
  }

  public static function find_one( $parameters = array(), $options = array() ) {
    return ZM_Object::_find_one(self::class, $parameters, $options);
  }

  // A val given as a list is its scalar members joined by commas. A list of only lists
  // is a malformed selection, so it becomes a value that matches nothing, not an empty
  // value, which is not a condition at all and would widen the filter.
  private static function list_val($list) {
    $scalars = array_filter($list, 'is_scalar');
    if (!count($scalars) and count(array_filter($list, 'is_array'))) return FilterTerm::NO_MATCH_VAL;
    return implode(',', $scalars);
  }

  // True when a term cannot match anything, such as a val made only of lists.
  public function has_no_match_term() {
    foreach ($this->terms() as $term) {
      if (isset($term['val']) and $term['val'] === FilterTerm::NO_MATCH_VAL) return true;
    }
    return false;
  }

  // zmfilter.pl compares the stored value as text, where a term that matches nothing here
  // can match everything (a not-equal term), so such a filter is not stored.
  public function save($new_values = null) {
    if ($new_values) $this->set($new_values);
    if ($this->has_no_match_term()) {
      $this->_last_error = 'A filter term has a value that cannot be read.';
      return false;
    }
    return parent::save();
  }

  public function terms() {
    if ( func_num_args() ) {
      $Query = $this->Query();
      $Query['terms'] = func_get_arg(0);
      $this->Query($Query);
    }
    $terms = $this->Query()['terms'] ?? array();
    if ( !is_array($terms) ) {
      return array();
    }
    $terms = array_values(array_filter($terms, 'is_array'));
    // A list given for a single-valued field (term[cnj][]=and) is not a value any reader of a term can use.
    foreach ($terms as &$term) {
      if (isset($term['val']) and is_array($term['val'])) $term['val'] = self::list_val($term['val']);
      if (isset($term['attr']) and !is_scalar($term['attr'])) {
        $term['attr'] = '';
        $term['val'] = FilterTerm::NO_MATCH_VAL;
      }
      if (isset($term['op']) and !is_scalar($term['op'])) $term['op'] = '=';
      foreach (array('cnj', 'obr', 'cbr', 'tablename', 'collate') as $field) {
        if (isset($term[$field]) and !is_scalar($term[$field])) unset($term[$field]);
      }
    }
    unset($term);
    return $terms;
  }

  /**
   * Id => label map limiting which monitors the Monitor term offers.
   *
   * The monitor attribute filters (Name, Capturing, Recording, Status, ...) do
   * not filter events; they narrow which monitors exist to choose between,
   * which is to say they decide what the Monitor term should offer. A view that
   * has applied them sets the survivors here before asking for a widget.
   * Unset, the term offers every monitor the user can view.
   */
  public function monitor_options() {
    if ( func_num_args() ) {
      $this->MonitorOptions = func_get_arg(0);
    }
    return $this->MonitorOptions;
  }

  // The following three fields are actually stored in the Query
  public function sort_field( ) {
    if (func_num_args()) {
      $Query = $this->Query();
      $Query['sort_field'] = func_get_arg(0);
      $this->Query($Query);
    }
    if (isset($this->Query()['sort_field'])) {
      $sf = $this->{'Query'}['sort_field'];
      // Accept either a bare column name or a comma-separated list of
      // <Column> [IS [NOT] NULL] expressions — the latter lets the NULLs-last
      // idiom (e.g. "EndDateTime IS NOT NULL, EndDateTime") round-trip cleanly.
      // The filter UI today only emits a single column; if/when it gains
      // multi-column sort, the same shape will continue to validate. Anything
      // outside this grammar is dropped so a stale URL/cookie/DB row can't
      // leak SQL fragments into data-sort-name.
      if (self::isValidSortExpression($sf)) {
        return $sf;
      }
      Warning('Ignoring malformed Filter sort_field "'.(is_scalar($sf) ? $sf : gettype($sf)).'"');
    }
    return ZM_WEB_EVENT_SORT_FIELD;
    #return $this->defaults{'sort_field'};
  }

  public function sort_asc( ) {
    if (func_num_args()) {
      $Query = $this->Query();
      $Query['sort_asc'] = func_get_arg(0);
      $this->Query($Query);
    }
    if (isset($this->Query()['sort_asc']) and is_scalar($this->Query()['sort_asc'])) {
      return $this->{'Query'}['sort_asc'];
    }
    return ZM_WEB_EVENT_SORT_ORDER == 'asc' ? 1 : 0;
    #return $this->defaults{'sort_asc'};
  }

  public function skip_locked() {
    if (func_num_args()) {
      $Query = $this->Query();
      $Query['skip_locked'] = func_get_arg(0);
      $this->Query($Query);
    }
    if (isset($this->Query()['skip_locked']) and is_scalar($this->Query()['skip_locked']))
      return $this->{'Query'}['skip_locked'];
    return false;
  }

  public function limit( ) {
    if ( func_num_args( ) ) {
      $Query = $this->Query();
      $Query['limit'] = func_get_arg(0);
      $this->Query($Query);
    }
    // Error($this->Query()['limit']);
    // limit is user-controlled (populated from the request via set()/Query())
    // and gets concatenated straight into SQL by callers. Coerce to int here
    // so a payload like "1 AND (SELECT ...)" can never survive to a LIMIT
    // clause. See GHSA-28mv-hqxw-qw84.
    if ( isset( $this->Query()['limit'] ) )
      return (int)$this->{'Query'}['limit'];
    return 0;
    #return $this->defaults{'limit'};
  }

  public function control($command, $server_id=null) {
    $Servers = $server_id ? array_filter([Server::find_one(array('Id'=>$server_id))]) : Server::find(array('Status'=>'Running'));
    if ( !count($Servers) ) {
      if ( !$server_id ) {
        # This will be the non-multi-server case
        $Servers = array(new Server());
      } else {
        Warning("Server not found for id $server_id");
      }
    }
    foreach ( $Servers as $Server ) {

      if ( (!defined('ZM_SERVER_ID')) or (!$Server->Id()) or (ZM_SERVER_ID==$Server->Id()) ) {
        # Local
        Debug("Controlling filter locally $command for server ".$Server->Id());
        daemonControl($command, 'zmfilter.pl', '--filter_id='.$this->{'Id'}.' --daemon');
      } else {
        # Remote case

        $url = $Server->UrlToIndex() . '?view=filter';
        if ( ZM_OPT_USE_AUTH ) {
          if ( ZM_AUTH_RELAY == 'hashed' ) {
            $url .= '&auth='.generateAuthHash(ZM_AUTH_HASH_IPS);
          } else if ( ZM_AUTH_RELAY == 'plain' ) {
            $url .= '&user='.urlencode($_SESSION['username'] ?? '');
            $url .= '&pass='.urlencode($_SESSION['password'] ?? '');
          } else if ( ZM_AUTH_RELAY == 'none' ) {
            $url .= '&user='.urlencode($_SESSION['username'] ?? '');
          }
        }
        $data = array();
        if ( defined('ZM_ENABLE_CSRF_MAGIC') ) {
          require_once('includes/csrf/csrf-magic.php');
          $data['__csrf_magic'] = csrf_get_tokens();
        }
        $data['action']='control';
        $data['object'] = 'filter';
        $data['command'] = $command;
        $data['Id'] = $this->Id();
        $data['ServerId'] = $Server->Id();

        // use key 'http' even if you send the request to https://...
        $options = array(
          'http' => array(
            'header'  => "Content-type: application/x-www-form-urlencoded\r\n",
            'method'  => 'POST',
            'content' => http_build_query($data),
            'timeout' => 10
          ),
          'ssl'=>array(
            'verify_peer'=>false,
            'verify_peer_name'=>false,
          )
        );
        $context  = stream_context_create($options);
        try {
          $result = @file_get_contents($url, false, $context);
          if ( $result === FALSE ) { /* Handle error */
            Error('Error restarting zmfilter.pl using '.urlForLog($url).': '.lastErrorForLog());
          }
        } catch ( Exception $e ) {
          Error("Except $e thrown trying to restart zmfilter");
        }
      } # end if local or remote
    } # end foreach erver
  } # end function control

  public function execute() {
    $command = ZM_PATH_BIN.'/zmfilter.pl --filter_id='.escapeshellarg($this->Id());
    $result = exec($command, $output, $status);
    Debug("$command status:$status output:".implode("\n", $output));
    return $status;
  }

  public function test_pre_sql_conditions() {
    if (count($this->pre_sql_conditions())) {
      foreach ($this->pre_sql_conditions() as $term) {
        if (!$term->test()) return false;
      }
    } # end if pre_sql_conditions
    return true;
  }

  public function test_post_sql_conditions($event) {
    if (count($this->post_sql_conditions())) {
      foreach ($this->post_sql_conditions() as $term) {
        if (!$term->test($event)) return false;
      }
    } # end if pre_sql_conditions
    return true;
  }

  function tree() {
    $terms = $this->terms();

    if ( count($terms) <= 0 ) {
      return false;
    }

    $StorageArea = NULL;

    $postfixExpr = array();
    $postfixStack = array();

    $priorities = array(
      '<' => 1,
      '<=' => 1,
      '>' => 1,
      '>=' => 1,
      '=' => 2,
      '!=' => 2,
      '=~' => 2,
      '!~' => 2,
      '=[]' => 2,
      'IN' => 2,
      '![]' => 2,
      'and' => 3,
      'or' => 4,
      'IS' => 2,
      'IS NOT' => 2,
    );

    for ( $i = 0; $i < count($terms); $i++ ) {
      $term = $terms[$i];
      if (!$term) {
        continue;
      } else if (!(new FilterTerm($this, $term))->valid()) {
        Debug("Term " .$term['attr'] . ' is not valid');
        continue;
      }
      if ( $i>0 and !empty($term['cnj']) ) {
        while ( true ) {
          if ( !count($postfixStack) ) {
            $postfixStack[] = array('type'=>'cnj', 'value'=>$term['cnj'], 'sqlValue'=>$term['cnj']);
            break;
          } else if ( $postfixStack[count($postfixStack)-1]['type'] == 'obr' ) {
            $postfixStack[] = array('type'=>'cnj', 'value'=>$term['cnj'], 'sqlValue'=>$term['cnj']);
            break;
          } else if ( $priorities[$term['cnj']] < $priorities[$postfixStack[count($postfixStack)-1]['value']] ) {
            $postfixStack[] = array('type'=>'cnj', 'value'=>$term['cnj'], 'sqlValue'=>$term['cnj']);
            break;
          } else {
            $postfixExpr[] = array_pop($postfixStack);
          }
        }
      } # end if ! empty cnj

      if ( !empty($term['obr']) ) {
        for ( $j = 0; $j < $term['obr']; $j++ ) {
          $postfixStack[] = array('type'=>'obr', 'value'=>$term['obr']);
        }
      }
      if ( !empty($term['attr']) ) {
        // Error($term['attr']);
        $dtAttr = false;
        switch ( $term['attr']) {
        case 'Tags':
          $sqlValue = 'T.Name';
          break;
        case 'Group':
          $sqlValue = 'M.Id';
        case 'Monitor':
          $sqlValue = 'M.Id';
          break;
        case 'MonitorName':
          $sqlValue = 'M.'.preg_replace( '/^Monitor/', '', $term['attr']);
          break;
        case 'ServerId':
          $sqlValue .= 'M.ServerId';
          break;
        case 'StorageServerId':
          $sqlValue .= '(SELECT Storage.ServerId FROM Storage WHERE Storage.Id=E.StorageId)';
          break;
        case 'FilterServerId':
          $sqlValue .= ZM_SERVER_ID;
          break;
        case 'CurrentDateTime':
          $sqlValue = 'NOW()';
          $dtAttr = true;
          break;
        case 'CurrentDate':
          $sqlValue = 'to_days(NOW())';
          $dtAttr = true;
          break;
        case 'CurrentTime':
          $sqlValue = 'extract(hour_second FROM NOW())';
          $dtAttr = true;
          break;
        case 'CurrentWeekday':
          $sqlValue = 'weekday(NOW())';
          $dtAttr = true;
          break;
        case 'DateTime':
        case 'StartDateTime':
          $sqlValue = 'E.StartDateTime';
          $dtAttr = true;
          break;
        case 'Date':
        case 'StartDate':
          $sqlValue = 'to_days(E.StartDateTime)';
          $dtAttr = true;
          break;
        case 'Time':
        case 'StartTime':
          $sqlValue = 'extract(hour_second from E.StartDateTime)';
          break;
        case 'Weekday':
        case 'StartWeekday':
          $sqlValue = 'weekday(E.StartDateTime)';
          break;
        case 'EndDateTime':
          $sqlValue = 'E.EndDateTime';
          $dtAttr = true;
          break;
        case 'EndDate':
          $sqlValue = 'to_days(E.EndDateTime)';
          $dtAttr = true;
          break;
        case 'EndTime':
          $sqlValue = 'extract(hour_second from E.EndDateTime)';
          break;
        case 'EndWeekday':
          $sqlValue = 'weekday(E.EndDateTime)';
          break;
        case 'Id':
        case 'Name':
        case 'MonitorId':
        case 'StorageId':
        case 'SecondaryStorageId':
        case 'Length':
        case 'Frames':
        case 'AlarmFrames':
        case 'TotScore':
        case 'AvgScore':
        case 'MaxScore':
        case 'Cause':
        case 'Notes':
        case 'StateId':
        case 'Archived':
          $sqlValue = 'E.'.$term['attr'];
          break;
        case 'DiskPercent':
          // Need to specify a storage area, so need to look through other terms looking for a storage area, else we default to ZM_EVENTS_PATH
          if ( ! $StorageArea ) {
            for ( $j = 0; $j < count($terms); $j++ ) {
              if ( isset($terms[$j]['attr']) and $terms[$j]['attr'] == 'StorageId' and isset($terms[$j]['val']) ) {
                $StorageArea = new Storage($terms[$j]['val']);
                break;
              }
            } // end foreach remaining term
            if ( ! $StorageArea ) $StorageArea = new Storage();
          } // end no StorageArea found yet
          $sqlValue = getDiskPercent($StorageArea);
          break;
        case 'DiskBlocks':
          // Need to specify a storage area, so need to look through other terms looking for a storage area, else we default to ZM_EVENTS_PATH
          if ( ! $StorageArea ) {
            for ( $j = 0; $j < count($terms); $j++ ) {
              if ( isset($terms[$j]['attr']) and $terms[$j]['attr'] == 'StorageId' and isset($terms[$j]['val']) ) {
                $StorageArea = new Storage($terms[$j]['val']);
                break;
              }
            } // end foreach remaining term
            if ( ! $StorageArea ) $StorageArea = new Storage();
          } // end no StorageArea found yet
          $sqlValue = getDiskBlocks($StorageArea);
          break;
        default :
          $sqlValue = $term['attr'];
          break;
        }
        if ( $dtAttr ) {
          $postfixExpr[] = array('type'=>'attr', 'value'=>$term['attr'], 'sqlValue'=>$sqlValue, 'dtAttr'=>true);
        } else {
          $postfixExpr[] = array('type'=>'attr', 'value'=>$term['attr'], 'sqlValue'=>$sqlValue);
        }
      } # end if attr

      $sqlValue = '';
      if ( isset($term['op']) ) {
        if ( empty($term['op']) ) {
          $term['op'] = '=';
        }
        switch ( $term['op']) {
        case '=' :
        case '!=' :
        case '>=' :
        case '>' :
        case '<' :
        case '<=' :
        case 'LIKE' :
        case 'NOT LIKE':
          $sqlValue = $term['op'];
          break;
        case '=~' :
          $sqlValue = 'regexp';
          break;
        case '!~' :
          $sqlValue = 'not regexp';
          break;
        case '=[]' :
        case 'IN' :
          $sqlValue = 'in (';
          break;
        case '![]' :
          $sqlValue = 'not in (';
          break;
        case 'IS' :
        case 'IS NOT' :
          if ( $term['val'] == 'Odd' )  {
            $sqlValue = ' % 2 = 1';
          } else if ( $term['val'] == 'Even' )  {
            $sqlValue = ' % 2 = 0';
          } else {
            $sqlValue = ' '.$term['op'];
          }
          break;
        default :
          Error('Unknown operator in filter '.$term['op']);
        }

        while ( true ) {
          if ( !count($postfixStack) ) {
            $postfixStack[] = array('type'=>'op', 'value'=>$term['op'], 'sqlValue'=>$sqlValue);
            break;
          } else if ( $postfixStack[count($postfixStack)-1]['type'] == 'obr' ) {
            $postfixStack[] = array('type'=>'op', 'value'=>$term['op'], 'sqlValue'=>$sqlValue);
            break;
          } else if ( $priorities[$term['op']] < $priorities[$postfixStack[count($postfixStack)-1]['value']] ) {
            $postfixStack[] = array('type'=>'op', 'value'=>$term['op'], 'sqlValue'=>$sqlValue );
            break;
          } else {
            $postfixExpr[] = array_pop($postfixStack);
          }
        } // end while
      } // end if operator

      if ( isset($term['val']) ) {
        $valueList = array();
        foreach ( preg_split('/["\'\s]*?,["\'\s]*?/', preg_replace('/^["\']+?(.+)["\']+?$/', '$1', $term['val'])) as $value ) {
          $value_upper = strtoupper($value);
          if ($value === FilterTerm::NO_MATCH_VAL) {
            $valueList[] = dbEscape($value);
            continue;
          }
          switch ( $term['attr'] ) {
          case 'Group':
            $value = Group::get_group_sql($value);
            break;
          case 'Tags':
            // Error($term['attr']);
          case 'MonitorName':
          case 'Name':
          case 'Cause':
          case 'Notes':
            if ( $term['op'] == 'LIKE' || $term['op'] == 'NOT LIKE' ) {
              $value = '%'.$value.'%';
            }
            $value = dbEscape($value);
            break;
          case 'MonitorServerId':
          case 'FilterServerId':
          case 'StorageServerId':
          case 'ServerId':
            if ( $value_upper == 'ZM_SERVER_ID' ) {
              $value = ZM_SERVER_ID;
            } else if ( $value_upper == 'NULL' ) {

            } else {
              $value = dbEscape($value);
            }
            break;
          case 'StorageId':
            $StorageArea = new Storage($value);
            if ( $value != 'NULL' )
              $value = dbEscape($value);
            break;
          case 'DateTime':
          case 'EndDateTime':
          case 'StartDateTime':
            if ($value) {
              if ( $value_upper != 'NULL' )
                $value = "'".date(STRF_FMT_DATETIME_DB, strtotime($value))."'";
            }
            break;
          case 'Date':
          case 'EndDate':
          case 'StartDate':
            if ($value) {
              $value = 'to_days(\''.date(STRF_FMT_DATETIME_DB, strtotime($value)).'\')';
            }
            break;
          case 'Time':
          case 'EndTime':
          case 'StartTime':
            if ($value) {
              $value = 'extract(hour_second from \''.date(STRF_FMT_DATETIME_DB, strtotime($value)).'\')';
            }
            break;
          default :
            if ( $value_upper != 'NULL' )
              $value = dbEscape($value);
          } // end switch attribute
          $valueList[] = $value;
        } // end foreach value
        $postfixExpr[] = array('type'=>'val', 'value'=>$term['val'], 'sqlValue'=>join(',', $valueList));
      } // end if has val

      if ( !empty($term['cbr']) ) {
        for ( $j = 0; $j < $term['cbr']; $j++ ) {
          while ( count($postfixStack) ) {
            $element = array_pop($postfixStack);
            if ( $element['type'] == 'obr' ) {
              $postfixExpr[count($postfixExpr)-1]['bracket'] = true;
              break;
            }
            $postfixExpr[] = $element;
          }
        }
      } #end if cbr
    } # end foreach term

    while ( count($postfixStack) ) {
      $postfixExpr[] = array_pop($postfixStack);
    }

    $exprStack = array();
    foreach ( $postfixExpr as $element ) {
      if ( $element['type'] == 'attr' || $element['type'] == 'val' ) {
        $node = array('data'=>$element, 'count'=>0);
        $exprStack[] = $node;
      } elseif ( $element['type'] == 'op' || $element['type'] == 'cnj' ) {
        $right = array_pop($exprStack);
        $left = array_pop($exprStack);
        $node = array('data'=>$element, 'count'=>2+($left?$left['count']:0)+($right?$right['count']:0), 'right'=>$right, 'left'=>$left);
        $exprStack[] = $node;
      } else {
        Fatal('Unexpected element type \''.$element['type'].'\', value \''.$element['value'].'\'');
      }
    }
    if ( count($exprStack) != 1 ) {
      Error('Expression stack has '.count($exprStack).' elements');
    }
    return array_pop($exprStack);
  } # end function tree

  function addTerm($term=false, $position=null) {
    if ( !FilterTerm::is_valid_attr($term['attr']) ) {
      Error('Unsupported filter attribute ' . $term['attr']);
      //return $this;
    }
    #if (!(new FilterTerm($this, $term))->valid()) {
      #Warning("Invalid term for ".$term['attr']. ' not adding to filter');
      #return $this;
    #}

    $terms = $this->terms();

    if ( (!isset($position)) or ($position > count($terms)) )
      $position = count($terms);
    else if ( $position < 0 )
      $position = 0;

    array_splice($terms, $position, 0, array($term ? $term : array()));
    $this->terms($terms);

    return $this;
  } # end function addTerm

  // Add a term that must hold whatever the filter's own terms say, such as the
  // monitors the user may view. The existing terms are bracketed first: with an
  // OR among them, "A or B and X" would still match every A.
  // A request whose brackets are not balanced loses its terms; only the required term applies.
  function addRequiredTerm($term) {
    $terms = $this->terms();
    if (count($terms)) {
      // The request's own brackets must balance: a term that closes the added bracket early,
      // or a negative count, would leave terms outside the limit. Drop the request's terms
      // in that case so only the required term applies.
      $depth = 0;
      $valid = true;
      foreach ($terms as $t) {
        foreach (array('obr', 'cbr') as $k) {
          if (isset($t[$k]) and $t[$k] !== '' and $t[$k] !== null and (!is_numeric($t[$k]) or (string)(int)$t[$k] !== (string)$t[$k] or (int)$t[$k] < 0)) $valid = false;
        }
        $depth += (int)($t['obr'] ?? 0);
        $depth -= (int)($t['cbr'] ?? 0);
        if ($depth < 0) $valid = false;
      }
      if ($depth != 0) $valid = false;
      if (!$valid) {
        Warning('Unbalanced brackets in filter terms, dropping them before adding the required term');
        $terms = array();
        $this->terms($terms);
      } else {
        $last = count($terms) - 1;
        $terms[0]['obr'] = (int)($terms[0]['obr'] ?? 0) + 1;
        $terms[$last]['cbr'] = (int)($terms[$last]['cbr'] ?? 0) + 1;
        $this->terms($terms);
      }
    }
    return $this->addTerm($term);
  }

  function addTerms($terms, $options=null) {
    foreach ( $terms as $term ) {
      $this->addTerm($term);
    }
    return $this;
  }

  // The sort field names a filter attribute; map it to a column of the Events() query,
  // as ZoneMinder::Filter does in Perl. MonitorName and Tags are not Events columns.
  public static function events_sort_sql($sort_field) {
    if (!$sort_field) return '';
    $parts = array();
    foreach (explode(',', $sort_field) as $part) {
      $parts[] = preg_replace_callback('/^\s*([A-Za-z][A-Za-z0-9_]*)/', function($m) {
        switch ($m[1]) {
        case 'MonitorName': return 'M.Name';
        case 'Tags': return '(SELECT GROUP_CONCAT(Name) FROM Tags WHERE Id IN (SELECT TagId FROM Events_Tags WHERE Events_Tags.EventId=E.Id))';
        case 'StartTime': return 'E.StartDateTime';
        case 'EndTime': return 'E.EndDateTime';
        case 'Secs': return 'E.Length';
        default: return 'E.'.$m[1];
        }
      }, trim($part));
    }
    return implode(', ', $parts);
  }

  function Events() {
    $events = array();
    if (!$this->test_pre_sql_conditions()) {
      Debug('Pre conditions failed, not doing sql');
      return $events;
    }

    $where = $this->sql() ? ' WHERE ('.$this->sql().')' : '';
    // $where = ' WHERE ( T.Name = "Bird" )';
    $sort_sql = self::events_sort_sql($this->sort_field());
    $sort = $sort_sql;
    // The direction applies to the last part; a part that names its own keeps it.
    if ($sort and !preg_match('/\s(?:ASC|DESC)$/i', $sort)) $sort .= ' '.($this->sort_asc() ? 'ASC' : 'DESC');

    // DISTINCT: the tag joins give one row per tag, and LIMIT must count events, not tags.
    $col_str = '
    DISTINCT E.*,
    M.Name 
     AS Monitor';

    $sql = '
    SELECT 
      ' .$col_str. ' 
    FROM `Events` 
      AS E 
    INNER JOIN Monitors 
      AS M 
      ON E.MonitorId = M.Id
    LEFT JOIN Events_Tags 
      AS ET 
      ON E.Id = ET.EventId 
    LEFT JOIN Tags 
      AS T 
      ON T.Id = ET.TagId 
    '.$where.($sort?' ORDER BY '.$sort:'');
    
    if ($this->limit() and !count($this->pre_sql_conditions()) and !count($this->post_sql_conditions())) {
      $sql .= ' LIMIT '.(int)$this->limit();
    }

    Debug('Calling the following sql query: ' .$sql);
    $query = dbQuery($sql);
    if (!$query) return $events;

    while ($row = dbFetchNext($query)) {
      $event = new Event($row);
      $event->remove_from_cache();
      if (!$this->test_post_sql_conditions($event)) {
        continue;
      }
      $events[] = $event;
      if ($this->limit() and (count($events) >= $this->limit())) {
        break;
      }
    } # end foreach row
    return $events;
  } # end Events()

  public static function attrTypes() {
    if (!self::$attrTypes) {
      self::$attrTypes = array(
        'AlarmFrames' => translate('AttrAlarmFrames'),
        'AlarmedZoneId' =>  translate('AttrAlarmedZone'),
        'Archived'    => translate('AttrArchiveStatus'),
        'AvgScore'    => translate('AttrAvgScore'),
        'Cause'       => translate('AttrCause'),
        'DiskBlocks'  => translate('AttrDiskBlocks'),
        'DiskPercent' => translate('AttrDiskPercent'),
        #'StorageDiskSpace'   => translate('AttrStorageDiskSpace'),
        'DiskSpace'   => translate('AttrEventDiskSpace'),
        'Emailed'     => translate('AttrEmailed'),
        'Executed'    => translate('AttrExecuted'),
        'Messaged'    => translate('AttrMessaged'),
        'Uploaded'    => translate('AttrUploaded'),
        'Videoed'     => translate('AttrVideoed'),
        'CurrentDateTime' => translate('Current DateTime'),
        'CurrentDate' => translate('Current Date'),
        'CurrentTime' => translate('Current Time'),
        'CurrentWeekday' => translate('Current Weekday'),
        'DateTime'    => translate('Date Time'),
        'EndDateTime'    => translate('AttrEndDateTime'),
        'EndDate'        => translate('AttrEndDate'),
        'EndTime'        => translate('AttrEndTime'),
        'EndWeekday'     => translate('AttrEndWeekday'),
        'ExistsInFileSystem'  => translate('ExistsInFileSystem'),
        'FilterServerId'     => translate('AttrFilterServer'),
        'Frames'      => translate('AttrFrames'),
        'Group'       => translate('Group'),
        'Id'          => translate('AttrId'),
        'Length'      => translate('AttrDuration'),
        'MaxScore'    => translate('AttrMaxScore'),
        'Monitor'   => translate('Monitor'),
        'MonitorId'   => translate('AttrMonitorId'),
        'MonitorName' => translate('AttrMonitorName'),
        'MonitorServerId'    => translate('AttrMonitorServer'),
        'Name'        => translate('AttrName'),
        'Notes'       => translate('AttrNotes'),
        'SecondaryStorageId'   => translate('AttrSecondaryStorageArea'),
        'ServerId'           => translate('AttrMonitorServer'),
        'StartDateTime'    => translate('AttrStartDateTime'),
        'StartDate'        => translate('AttrStartDate'),
        'StartTime'        => translate('AttrStartTime'),
        'StartWeekday'     => translate('AttrStartWeekday'),
        'StateId'            => translate('AttrStateId'),
        'StorageId'           => translate('AttrStorageArea'),
        'StorageServerId'    => translate('AttrStorageServer'),
        'SystemLoad'  => translate('AttrSystemLoad'),
        'Tags'         => translate('Tags'),
        'TotScore'    => translate('AttrTotalScore'),
      );
    }
    return self::$attrTypes;
  }

  public static function booleanValues() {
    if (!self::$booleanValues) {
      self::$booleanValues = array(
        'false' => translate('False'),
        'true' => translate('True')
      );
    }
    return self::$booleanValues;
  }

  // The Events table's per-event action flags. They are tinyint(3) unsigned,
  // so the value widget offers False (0) and True (1).
  public static function stateAttrs() {
    return array('Videoed', 'Uploaded', 'Emailed', 'Messaged', 'Executed');
  }

  public static function stateTypes() {
    if (!self::$stateTypes) {
      self::$stateTypes = array(
        '0' => translate('False'),
        '1' => translate('True')
      );
    }
    return self::$stateTypes;
  }

  public static function is_isnot_opTypes() {
    if (!self::$is_isnot_opTypes) {
      self::$is_isnot_opTypes = array(
        'IS'  => translate('OpIs'),
        'IS NOT'  => translate('OpIsNot'),
      );
    }
    return self::$is_isnot_opTypes;
  }

  public static function tags_opTypes() {
    if (!self::$tags_opTypes) {
      self::$tags_opTypes = array(
        '=' => translate('OpEq'),
        '!=' => translate('OpNe'),
      );
    }
    return self::$tags_opTypes;
  }

  public static function opTypes() {
    if (!self::$opTypes) {
      self::$opTypes = array(
        '='   => translate('OpEq'),
        '!='  => translate('OpNe'),
        '>='  => translate('OpGtEq'),
        '>'   => translate('OpGt'),
        '<'   => translate('OpLt'),
        '<='  => translate('OpLtEq'),
        '=~'  => translate('OpMatches'),
        '!~'  => translate('OpNotMatches'),
        '=[]' => translate('OpIn'),
        '![]' => translate('OpNotIn'),
        'IS'  => translate('OpIs'),
        'IS NOT'  => translate('OpIsNot'),
        'LIKE' => translate('OpLike'),
        'NOT LIKE' => translate('OpNotLike'),
      );
    }
    return self::$opTypes;
  }

  public static function archiveTypes() {
    if (!self::$archiveTypes) {
      self::$archiveTypes = array(
        '' => translate('All'),
        '0' => translate('ArchUnarchived'),
        '1' => translate('ArchArchived')
      );
    }
    return self::$archiveTypes;
  }

  //
  // This displays filters from the filters page.
  //
  public function widget() {
    $html = '<table id="fieldsTable" class="filterTable"><tbody>';
    $opTypes = $this->opTypes();
    $archiveTypes = $this->archiveTypes();

    $terms = $this->terms();
    $obracketTypes = array();
    $cbracketTypes = array();
    if ( count($terms) ) {
      for ( $i = 0; $i <= count($terms)-2; $i++ ) {
        $obracketTypes[$i] = str_repeat('(', $i);
        $cbracketTypes[$i] = str_repeat(')', $i);
      }
    }

    $is_isnot_opTypes = $this->is_isnot_opTypes();
    $booleanValues = $this->booleanValues();
    $stateTypes = $this->stateTypes();

    $conjunctionTypes = getFilterQueryConjunctionTypes();
    $storageareas = null;
    $weekdays = array();
    for ( $i = 0; $i < 7; $i++ ) {
      $weekdays[$i] = date('D', mktime(12, 0, 0, 1, $i+1, 2001));
    }
    $states = array();
    foreach ( dbFetchAll('SELECT `Id`, `Name` FROM `States` ORDER BY lower(`Name`) ASC') as $state_row ) {
      $states[$state_row['Id']] = validHtmlStr($state_row['Name']);
    }
    $servers = array();
    $servers['ZM_SERVER_ID'] = 'Current Server';
    $servers['NULL'] = 'No Server';
    global $Servers;
    foreach ( $Servers as $server ) {
      $servers[$server->Id()] = validHtmlStr($server->Name());
    }
    $monitors = array();
    $monitor_names = array();
    foreach ( dbFetchAll('SELECT `Id`, `Name` FROM `Monitors` WHERE Deleted=false ORDER BY lower(`Name`) ASC') as $monitor ) {
      if ( visibleMonitor($monitor['Id']) ) {
        $monitors[$monitor['Id']] = new Monitor($monitor);
        $monitor_names[] = validHtmlStr($monitor['Name']);
      }
    }
    $zones = array();
    foreach ( dbFetchAll('SELECT Id, Name, MonitorId FROM Zones WHERE EXISTS (SELECT * FROM Monitors WHERE Monitors.Id=MonitorId AND Monitors.Deleted=false) ORDER BY lower(`Name`) ASC') as $zone ) {
      if ( visibleMonitor($zone['MonitorId']) ) {
        if ( isset($monitors[$zone['MonitorId']]) ) {
          $zone['Name'] = validHtmlStr($monitors[$zone['MonitorId']]->Name().': '.$zone['Name']);
          $zones[$zone['Id']] = new Zone($zone);
        }
      }
    }
    $availableTags = array('0'=>translate('No Tag'), '-1'=>translate('Any Tag'));
    foreach ( dbFetchAll('SELECT Id, Name FROM Tags ORDER BY lower(`Name`) ASC') AS $tag ) {
      $availableTags[$tag['Id']] = validHtmlStr($tag['Name']);
    }

    for ($i=0; $i < count($terms); $i++) {
      $term = $terms[$i];
      if ( ! isset( $term['op'] ) )
        $term['op'] = '=';
      if ( ! isset( $term['attr'] ) )
        $term['attr'] = 'Id';
      if ( ! isset( $term['val'] ) )
        $term['val'] = '';
      if ( ! isset( $term['cnj'] ) )
        $term['cnj'] = 'and';
      if ( ! isset( $term['cbr'] ) )
        $term['cbr'] = '';
      if ( ! isset( $term['obr'] ) )
        $term['obr'] = '';
      $html .= '<tr>'.PHP_EOL;
      $html .= ($i == 0) ?  '<td>&nbsp;</td>' : '<td>'.htmlSelect("filter[Query][terms][$i][cnj]", $conjunctionTypes, $term['cnj'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
      $html .= '<td>'. ( count($terms) > 2 ? htmlSelect("filter[Query][terms][$i][obr]", $obracketTypes, $term['obr'], ['class'=>'chosen', 'data-placeholder'=>' ']) : '&nbsp;').'</td>'.PHP_EOL;
      $html .= '<td>'.htmlSelect("filter[Query][terms][$i][attr]", $this->attrTypes(), $term['attr'], array('data-on-change-this'=>'checkValue', 'class'=>'chosen chosen-full-width')).'</td>'.PHP_EOL;
      if ( isset($term['attr']) ) {
        if ( $term['attr'] == 'Archived' ) {
          $html .= '<td>'.translate('OpEq').'<input type="hidden" name="filter[Query][terms]['.$i.'][op]" value="="/></td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val]", $archiveTypes, $term['val'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
        } else if ( $term['attr'] == 'Tags') {
          // Error($term['attr']);
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $options = ['class'=>'chosen chosen-full-width', 'multiple'=>'multiple'];
          $selected = self::decode_multi($term['val']);
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val][]", $availableTags, $selected, $options).'</td>'.PHP_EOL;
          // These echo statements print these variables at the top of the view for debugging.
          // echo '<div style="background-color:orange"><pre>availableTags: '; print_r($availableTags); echo '</pre></div>';
          // echo '<div style="background-color:lightblue"><pre>selected: '; print_r($selected); echo '</pre></div>';
          // echo '<div style="background-color:green"><pre>options: '; print_r($options); echo '</pre></div>';

        } else if ( $term['attr'] == 'DateTime' || $term['attr'] == 'StartDateTime' || $term['attr'] == 'EndDateTime') {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td><input type="text" name="filter[Query][terms]['.$i.'][val]" id="filter[Query][terms]['.$i.'][val]" value="'.(isset($term['val'])?validHtmlStr(preg_replace('/(\d)T(\d)/', '$1 $2', $term['val'])):'').'"/></td>'.PHP_EOL;
        } else if ( $term['attr'] == 'Date' || $term['attr'] == 'StartDate' || $term['attr'] == 'EndDate' ) {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td><input type="text" name="filter[Query][terms]['.$i.'][val]" id="filter[Query][terms]['.$i.'][val]" value="'.(isset($term['val'])?validHtmlStr($term['val']):'').'"/></td>'.PHP_EOL;
        } else if ( $term['attr'] == 'StartTime' || $term['attr'] == 'EndTime' ) {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td><input type="text" name="filter[Query][terms]['.$i.'][val]" id="filter[Query][terms]['.$i.'][val]" value="'.(isset($term['val'])?validHtmlStr(preg_replace('/(\d)T(\d)/', '$1 $2', $term['val'])):'' ).'"/></td>'.PHP_EOL;
        } else if ( $term['attr'] == 'ExistsInFileSystem' or in_array($term['attr'], self::stateAttrs()) ) {
          $values = ($term['attr'] == 'ExistsInFileSystem') ? $booleanValues : $stateTypes;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $is_isnot_opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val]", $values, $term['val'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
        } else if ( $term['attr'] == 'Group') {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val]", Group::get_dropdown_options(), $term['val'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
        } else if ( $term['attr'] == 'StateId' ) {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val]", $states, $term['val'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
        } else if ( strpos($term['attr'], 'Weekday') !== false ) {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val]", $weekdays, $term['val'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
        } else if ( $term['attr'] == 'Monitor' ) {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $selected = self::decode_multi($term['val']);
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val][]", $monitors, $selected, ['class'=>'chosen chosen-full-width', 'multiple'=>'multiple']).'</td>'.PHP_EOL;
        } else if ( $term['attr'] == 'MonitorName' ) {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val][]", array_combine($monitor_names,$monitor_names), self::decode_multi($term['val']),
          ['class'=>'chosen chosen-full-width', 'multiple'=>'multiple']).'</td>'.PHP_EOL;
        } else if ( $term['attr'] == 'ServerId' || $term['attr'] == 'MonitorServerId' || $term['attr'] == 'StorageServerId' || $term['attr'] == 'FilterServerId' ) {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val][]", $servers, self::decode_multi($term['val']),
          ['class'=>'chosen chosen-full-width', 'multiple'=>'multiple']).'</td>'.PHP_EOL;
        } else if ( ($term['attr'] == 'StorageId') || ($term['attr'] == 'SecondaryStorageId') ) {
          if (!$storageareas) {
            $storageareas = array('' => array('Name'=>'NULL Unspecified'), '0' => array('Name'=>'Zero')) + ZM_Object::Objects_Indexed_By_Id('ZM\Storage');
          }

          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val][]", $storageareas, self::decode_multi($term['val']),
          ['class'=>'chosen chosen-full-width', 'multiple'=>'multiple']).'</td>'.PHP_EOL;
        } elseif ( $term['attr'] == 'AlarmedZoneId' ) {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][val][]", $zones, self::decode_multi($term['val']),
          ['class'=>'chosen chosen-full-width', 'multiple'=>'multiple']).'</td>'.PHP_EOL;
        } else {
          $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
          $html .= '<td><input type="text" name="filter[Query][terms]['.$i.'][val]" value="'.validHtmlStr($term['val']).'"/></td>'.PHP_EOL;
        }
      } else { # no attr ?
        $html .= '<td>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op'], ['class'=>'chosen chosen-full-width']).'</td>'.PHP_EOL;
        $html .= '<td><input type="text" name="filter[Query][terms]['.$i.'][val]" value="'.(isset($term['val'])?validHtmlStr($term['val']):'' ).'"/></td>'.PHP_EOL;
      }
      $html .= '<td>'.( count($terms) > 2 ? htmlSelect("filter[Query][terms][$i][cbr]", $cbracketTypes, $term['cbr'], ['class'=>'chosen', 'data-placeholder'=>' ']) : '&nbsp;').'</td>'.PHP_EOL;
      $html .= '<td>
                <button type="button" data-on-click-this="addTerm">+</button>
                <button type="button" data-on-click-this="delTerm" '.(count($terms) == 1 ? 'disabled' : '' ).'>-</button>
              </td>
            </tr>
';
    } # end foreach term
    $html .= '</tbody></table>';
    // Error($html);
    return $html;
  }  # end function widget()

  // Decode a multi-value term value or cookie into an array of ids/strings.
  // Cookies are written JSON-encoded by skin.js setCookie(), but legacy cookies
  // (and pasted values) may be plain comma-separated, so fall back to explode.
  static function decode_multi($raw) {
    if ($raw === null or $raw === '')
      return array();
    if (is_array($raw))
      return $raw;
    $decoded = json_decode($raw, true);
    if (is_array($decoded))
      return $decoded;
    if ($decoded !== null)  # scalar JSON value like a bare number
      return array($decoded);
    return explode(',', $raw);
  }

  //
  // This displays filters from the events page.
  //
  public function simple_widget() {
    $html = '<div id="fieldsTable" class="filterTable controlHeader">';
    $terms = $this->terms();
    $attrTypes = $this->attrTypes();
    $opTypes = $this->opTypes();
    $archiveTypes = $this->archiveTypes();
    $is_isnot_opTypes = $this->is_isnot_opTypes();
    $booleanValues = $this->booleanValues();
    $stateTypes = $this->stateTypes();
    $storageareas= null;
    $zones = null;
    $states = array();
    foreach ( dbFetchAll('SELECT `Id`, `Name` FROM `States` ORDER BY lower(`Name`) ASC') as $state_row ) {
      $states[$state_row['Id']] = validHtmlStr($state_row['Name']);
    }
    $servers = array();
    $servers['ZM_SERVER_ID'] = 'Current Server';
    $servers['NULL'] = 'No Server';
    global $Servers;
    foreach ( $Servers as $server ) {
      $servers[$server->Id()] = validHtmlStr($server->Name());
    }
    $weekdays = array();
    for ( $i = 0; $i < 7; $i++ ) {
      $weekdays[$i] = date('D', mktime(12, 0, 0, 1, $i+1, 2001));
    }
    $availableTags = array('0'=>translate('No Tag'), '-1'=>translate('Any Tag'));
    foreach ( dbFetchAll('SELECT Id, Name FROM Tags ORDER BY lower(`Name`) ASC') AS $tag ) {
      $availableTags[$tag['Id']] = validHtmlStr($tag['Name']);
    }

    for ($i=0; $i < count($terms); $i++) {
      $term = $terms[$i];
      if ( ! isset( $term['op'] ) )
        $term['op'] = '=';
      if ( ! isset( $term['attr'] ) )
        $term['attr'] = 'Id';
      if ( ! isset( $term['val'] ) )
        $term['val'] = '';
      if ( ! isset( $term['cnj'] ) )
        $term['cnj'] = 'and';
      if ( ! isset( $term['cbr'] ) )
        $term['cbr'] = '';
      if ( ! isset( $term['obr'] ) )
        $term['obr'] = '';

      #$html .= ($i == 0) ?  '' : htmlSelect("filter[Query][terms][$i][cnj]", $conjunctionTypes, $term['cnj']).PHP_EOL;
      $html .= ($i == 0) ?  '' : html_input("filter[Query][terms][$i][cnj]", 'hidden', $term['cnj']).PHP_EOL;
      if ( isset($term['attr']) ) {
        if (($term['attr'] == 'Tags') and (count($availableTags)<=1)) {
          continue;
        }
        $html .= '<span class="term '.validHtmlStr($term['attr']).'"><span class="term-label-wrapper"><label>'.$attrTypes[$term['attr']].'</label>';
        $html .= html_input("filter[Query][terms][$i][attr]", 'hidden', $term['attr']);
        $html .= html_input("filter[Query][terms][$i][op]", 'hidden', $term['op']).PHP_EOL;
        $html .= '<span>'.validHtmlStr($term['op']).'</span></span>'.PHP_EOL;
        #$html .= '<span>'.htmlSelect("filter[Query][terms][$i][op]", $opTypes, $term['op']).'</span>'.PHP_EOL;

        if ( $term['attr'] == 'Archived' ) {
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $archiveTypes, $term['val'],['id'=>'filterArchived', 'class'=>'chosen chosen-auto-width']).PHP_EOL;
          $html .= '</span>';
        } else if ( $term['attr'] == 'Tags' ) {
          $selected = self::decode_multi($term['val']);
          // echo '<pre>selected: '; echo $term['val']."<br/>"; print_r($selected); echo '</pre>';
          $options = ['id'=>'filterTags', 'class'=>'chosen chosen-auto-width', 'multiple'=>'multiple', 'data-placeholder'=>translate('All Tags')];
          if (isset($term['cookie'])) {
            $options['data-cookie'] = $term['cookie'];

          }
          // These echo statements print these variables at the top of the view for debugging.
          // echo '<div style="background-color:orange"><pre>availableTags: '; print_r($availableTags); echo '</pre></div>';
          // echo '<div style="background-color:lightblue"><pre>selected: '; print_r($selected); echo '</pre></div>';
          // echo '<div style="background-color:green"><pre>options: '; print_r($options); echo '</pre></div>';

            $html .= '<span class="term-value-wrapper">';
            $html .= htmlSelect("filter[Query][terms][$i][val]", $availableTags, $selected, $options).PHP_EOL;
            $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
            $html .= '</span>';
          // $html .= '<span>'.htmlSelect("filter[Query][terms][$i][val]", array_combine($availableTags,$availableTags), $term['val'],
          // $options).'</span>'.PHP_EOL;
          // $html .= '<span>'.htmlSelect("filter[Query][terms][$i][val]", $availableTags, $term['val'], $options).'</span>'.PHP_EOL;

          // Debug doesn't work here.
          // Debug('$availableTags: '.$availableTags);
          // Debug('$selected: '.$selected);
          // Debug('$options: '.$options);

        } else if ( $term['attr'] == 'DateTime' || $term['attr'] == 'StartDateTime' || $term['attr'] == 'EndDateTime') {
          $html .= '<span class="term-value-wrapper">';
          $html .= '<input type="text" class="term-value datetimepicker" name="filter[Query][terms]['.$i.'][val]"';
          if (isset($term['id'])) {
            $html .= ' id="'.validHtmlStr($term['id']).'"';
          } else {
            $html .= ' id="filter[Query][terms]['.$i.'][val]"';
          }
          if (isset($term['cookie'])) {
            $html .= ' data-cookie="'.validHtmlStr($term['cookie']).'"';
          }
          $html .= ' value="'.(isset($term['val'])?validHtmlStr(preg_replace('/(\d)T(\d)/', '$1 $2', $term['val'])):'').'"';

          if (!isset($term['placeholder'])) $term['placeholder'] = translate('Attr'.$term['attr']);
          $html .= ' placeholder="'.validHtmlStr($term['placeholder']).'"/>'.PHP_EOL;
          $html .= '</span>';
        } else if ( $term['attr'] == 'Date' || $term['attr'] == 'StartDate' || $term['attr'] == 'EndDate' ) {
          $html .= '<span class="term-value-wrapper">';
          $html .= '<input type="text" class="term-value datepicker" name="filter[Query][terms]['.$i.'][val]" id="filter[Query][terms]['.$i.'][val]"';
          if (isset($term['cookie'])) {
            $html .= ' data-cookie="'.validHtmlStr($term['cookie']).'"';
          }
          $html .= ' value="'.(isset($term['val'])?validHtmlStr($term['val']):'').'" placeholder="'.translate('Attr'.$term['attr']).'"';
          $html .= '/></span>'.PHP_EOL;
        } else if ( $term['attr'] == 'StartTime' || $term['attr'] == 'EndTime' ) {
          $html .= '<span class="term-value-wrapper">';
          $html .= '<input type="text" name="filter[Query][terms]['.$i.'][val]" id="filter[Query][terms]['.$i.'][val]" value="'.(isset($term['val'])?validHtmlStr(preg_replace('/(\d)T(\d)/', '$1 $2', $term['val'])):'' ).'"/>'.PHP_EOL;
          $html .= '</span>';
        } else if ( $term['attr'] == 'ExistsInFileSystem' or in_array($term['attr'], self::stateAttrs()) ) {
          $values = ($term['attr'] == 'ExistsInFileSystem') ? $booleanValues : $stateTypes;
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $values, $term['val'], ['class'=>'chosen chosen-auto-width']).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else if ( $term['attr'] == 'Group') {
          $selected = self::decode_multi($term['val']);
          $attrs = ['class'=>'term-value chosen chosen-auto-width',
            'multiple'=>'multiple',
            'data-placeholder'=>translate('All Groups')];
          if (isset($term['cookie'])) {
            $attrs['data-cookie'] = $term['cookie'];
          }
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", Group::get_dropdown_options(), $selected, $attrs).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else if ( $term['attr'] == 'StateId' ) {
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $states, $term['val'], ['class'=>'chosen chosen-auto-width']).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else if ( strpos($term['attr'], 'Weekday') !== false ) {
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $weekdays, $term['val'], ['class'=>'chosen chosen-auto-width']).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else if ( $term['attr'] == 'Monitor' ) {
          $monitors = $this->monitor_options();
          if ($monitors === null) {
            $monitors = [];
            foreach (Monitor::find(['Deleted'=>false], ['order'=>'lower(Name)']) as $m) {
              if ($m->canView()) {
                $monitors[$m->Id()] = $m->Id().' '.validHtmlStr($m->Name());
              }
            }
          }
          $selected = self::decode_multi($term['val']);
          // echo '<pre>Monitor selected: '; print_r($selected); echo '</pre>';
          $options = ['class'=>'term-value chosen chosen-auto-width', 'multiple'=>'multiple', 'data-placeholder'=>translate('All Monitors')];
          if (isset($term['cookie'])) {
            $options['data-cookie'] = $term['cookie'];

          }
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $monitors, $selected, $options).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else if ( $term['attr'] == 'MonitorName' ) {
          $monitor_names = [];
          foreach (Monitor::find(['Deleted'=>false], ['order'=>'lower(Name)']) as $m) {
            if ($m->canView()) {
              $monitor_names[$m->Name()] = validHtmlStr($m->Name());
            }
          }
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", array_combine($monitor_names,$monitor_names), $term['val'],
            ['class'=>'term-value chosen chosen-auto-width', 'multiple'=>'multiple', 'data-placeholder'=>translate('All Monitors')]).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else if ( $term['attr'] == 'ServerId' || $term['attr'] == 'MonitorServerId' || $term['attr'] == 'StorageServerId' || $term['attr'] == 'FilterServerId' ) {
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $servers, $term['val'],
            ['class'=>'term-value chosen chosen-auto-width', 'multiple'=>'multiple']).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else if ( ($term['attr'] == 'StorageId') || ($term['attr'] == 'SecondaryStorageId') ) {
          if (!$storageareas) {
            $storageareas = array('' => array('Name'=>'NULL Unspecified'), '0' => array('Name'=>'Zero')) + ZM_Object::Objects_Indexed_By_Id('ZM\Storage');
          }
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $storageareas, $term['val'],
            ['class'=>'term-value chosen chosen-auto-width', 'multiple'=>'multiple']).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else if ( $term['attr'] == 'AlarmedZoneId' ) {
          if (!$zones) {
            $zones = array();
            foreach ( dbFetchAll('SELECT Zones.Id, Zones.Name, Zones.MonitorId, Monitors.Name AS MonitorName FROM Zones INNER JOIN Monitors ON Monitors.Id=Zones.MonitorId WHERE Monitors.Deleted=false ORDER BY lower(Monitors.Name), lower(Zones.Name) ASC') as $zone ) {
              if ( visibleMonitor($zone['MonitorId']) ) {
                $zones[$zone['Id']] = validHtmlStr($zone['MonitorName'].': '.$zone['Name']);
              }
            }
          }
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $zones, $term['val'],
            ['class'=>'term-value chosen chosen-auto-width', 'multiple'=>'multiple']).PHP_EOL;
          $html .= '</span>';
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
        } else if ( $term['attr'] == 'Notes' ) {
          $attrs = ['id'=>'filterNotes', 'class'=>'term-value chosen chosen-auto-width', 'multiple'=>'multiple', 'data-placeholder'=>translate('Event Type')];
          $selected = self::decode_multi($term['val']);
          if (isset($term['cookie'])) {
            $attrs['data-cookie'] = $term['cookie'];

          }
          $options = [
            'Motion' => 'Motion',
            'ONVIF' => 'ONVIF',
            'Linked' => 'Linked',
            'detected' => 'Any Object',
            'aplr' => 'Any license plate',
            'person'=>'Person',
            'boat' => 'Boat',
            'bus'  => 'Bus',
            'car' => 'Car',
            'truck' => 'Truck',
            'vehicle' => 'Vehicle'];
          $html .= '<span class="term-value-wrapper">';
          $html .= htmlSelect("filter[Query][terms][$i][val]", $options, $selected, $attrs).PHP_EOL;
          $html .= $this->addButtonForFilterSelect("filter[Query][terms][$i][val]");
          $html .= '</span>';
        } else {
          #$html .= $term['attr'];
          $html .= '<span class="term-value-wrapper">';
          $html .= '<input  class="term-value"type="text" name="filter[Query][terms]['.$i.'][val]" value="'.validHtmlStr($term['val']).'"/>'.PHP_EOL;
          $html .= '</span>';
        }
      } else { # no attr ?
        $html .= '<span class="term-value-wrapper">';
        $html .= '<input class="term-value" type="text" name="filter[Query][terms]['.$i.'][val]" value="'.(isset($term['val'])?validHtmlStr($term['val']):'' ).'"/></span>'.PHP_EOL;
        $html .= '</span>';
      }

      $html .= '</span>';
    } # end foreach term
    $html .= '</div>';
    // Error($html);
    return $html;
  }  # end function simple_widget()

  public function has_term($attr, $op=null) {
    foreach ($this->terms() as $term) {
      if (($term['attr'] == $attr) and ((!$op) or ($term['op']==$op)) ) return $term;
    }
    return false;
  }
  // Given an array of attr, sort terms by attr
  public function sort_terms($sort) {
    $new_terms = [];
    $old_terms = $this->terms();
    // Moving a term past an "or" or a bracket changes which events match
    foreach ($old_terms as $i => $term) {
      if (!empty($term['obr']) or !empty($term['cbr'])
        or ($i > 0 and !empty($term['cnj']) and $term['cnj'] !== 'and')) {
        $this->terms($old_terms);
        return;
      }
    }
    foreach ($sort as $attr) {
      for ($i=0; $i < count($old_terms); $i++) {
        if ($old_terms[$i]['attr'] == $attr) {
          if (empty($old_terms[$i]['cnj'])) {
            $old_terms[$i]['cnj'] = 'and';
          }
          $new_terms[] = $old_terms[$i];
          array_splice($old_terms, $i, 1);
          $i--;
        }
      }
    }
    if (count($old_terms)) {
      $new_terms = array_merge($new_terms, $old_terms);
    }
    // The first term's cnj is not used, so a term that was first joins the others with and
    for ($i = 1; $i < count($new_terms); $i++) {
      $new_terms[$i]['cnj'] = 'and';
    }
    $this->terms($new_terms);
  }

  public function remove_invalid_terms() {
    $new_terms = [];
    $old_terms = $this->terms();
    foreach ($old_terms as $term) {
      $Term = new FilterTerm($this, $term);
      if ($Term->valid())
        $new_terms[] = $term;
    }
    $this->terms($new_terms);
  }

  public function canDelete($u=null) {
    global $user;
    if (!$u) $u = $user;
    if ($u->canEdit('System') or ($this->UserId() == $u->Id())) return true;
    return false;
  }

  public function canView($u=null) {
    global $user;
    if (!$u) $u = $user;
    // System viewers can inspect any filter. Otherwise you must own it. An
    // unsaved/transient filter (no Id) is built from the requester's own input
    // (e.g. the filterdebug modal), so treat it as viewable by the requester.
    if ($u->canView('System') or ($this->UserId() == $u->Id()) or !$this->Id()) return true;
    return false;
  }

  public function hasAutoAction() {
    return ($this->AutoDelete() or $this->AutoUnarchive() or $this->AutoArchive() or
      $this->AutoMove() or $this->AutoCopy() or $this->AutoVideo() or
      $this->AutoUpload() or $this->AutoEmail() or $this->AutoMessage());
  }

  // True when every monitor the user may not view is excluded by the terms: an
  // AND-ed Monitor term naming only monitors the user can view. Event::canEdit()
  // asks for monitor view plus Events edit, so view is the matching bar.
  public function limitedToViewableMonitors($u=null) {
    global $user;
    if (!$u) $u = $user;
    $restricted = false;
    foreach (Monitor::find(['Deleted'=>false]) as $m) {
      if (!$m->canView($u)) {
        $restricted = true;
        break;
      }
    }
    if (!$restricted) return true;

    $limited = false;
    foreach ($this->terms() as $i => $term) {
      if ($i and isset($term['cnj']) and strtolower($term['cnj']) == 'or') return false;
      if (!isset($term['attr']) or $term['attr'] != 'Monitor') continue;
      $op = empty($term['op']) ? '=' : $term['op'];
      if (!in_array($op, ['=', '=[]', 'IN'])) continue;
      $ids = array_filter(self::decode_multi($term['val'] ?? ''), function($v) { return $v !== '' and $v !== null; });
      if (!count($ids)) continue;
      $ok = true;
      foreach ($ids as $id) {
        $m = Monitor::find_one(['Id'=>$id]);
        if (!$m or !$m->canView($u)) {
          $ok = false;
          break;
        }
      }
      if ($ok) $limited = true;
    }
    return $limited;
  }

  public function canEdit($u=null) {
    global $user;
    if (!$u) $u=$user;
    if ($u->canEdit('System')) return true;

    // Below here the user is not a System editor, so may only act on filters
    // that they own.
    if ($this->UserId() != $u->Id()) return false;

    // AutoExecuteCmd is run verbatim as an OS command by zmfilter.pl, which is
    // equivalent to shell access on the server. Restrict it to System editors,
    // who were already granted access above.
    if ($this->AutoExecute()) return false;

    // zmfilter.pl runs a filter on every monitor, whatever its owner may edit, so
    // a filter with an action must itself be limited to monitors the owner can edit.
    if ($this->hasAutoAction() and !$this->limitedToViewableMonitors($u)) return false;

    // Users who can edit Events may run filters that change events
    // (move/copy/delete/archive/etc).
    if ($u->canEdit('Events')) return true;

    // View-only users may only run filters that neither change events nor
    // trigger side effects. Deny if ANY auto action is enabled.
    if ($u->canView('Events')) {
      if (!(
        $this->AutoDelete() or
        $this->AutoUnarchive() or
        $this->AutoArchive() or
        $this->AutoMove() or
        $this->AutoCopy() or
        $this->AutoTag() or
        $this->AutoVideo() or
        $this->AutoUpload() or
        $this->AutoEmail() or
        $this->AutoMessage()
      )) {
        return true;
      }
    }
    return false;
  }

  function addButtonForFilterSelect($nameSelect) {
    if (isset($_COOKIE['zmUseOldMenuView']) and $_COOKIE["zmUseOldMenuView"] === 'true') {
      $html = '';
    } else {
      $html = PHP_EOL . '
        <span class="btn-term-remove-all">
          <button type="button" name="deleteBtn" data-on-click-this="resetSelectElement" data-select-target="'.$nameSelect.'">
            <i class="material-icons">clear</i>
            <span class="text"></span>
          </button>
        </span>' . PHP_EOL;
    }
    return $html;
  }
} # end class Filter
?>
