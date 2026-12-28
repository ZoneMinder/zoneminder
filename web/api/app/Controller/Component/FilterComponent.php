<?php
App::uses('Component', 'Controller');
App::uses('ConnectionManager', 'Model');

class FilterComponent extends Component {

	/**
	 * Valid MySQL operands that can be used from namedParams with two operands
	 * where the right-hand side (RHS) is a literal.
	 * These came from https://dev.mysql.com/doc/refman/8.0/en/non-typed-operators.html
	 */
	public $twoOperandSQLOperands = array(
					      //'AND',
					      //'&&',
					      '=',
					      //':=',
					      //'BETWEEN ... AND ...',
					      //'BINARY',
					      //'&',
					      //'~',
					      //'|',
					      //'^',
					      //'CASE',
					      //'DIV',
					      '/',
					      '=',
					      '<=>',
					      '>',
					      '>=',
					      'IS',
					      'IS NOT',
					      //'IS NOT NULL',
					      //'IS NULL',
					      //'->',
					      //'->>',
					      '<<',
					      '<',
					      '<=',
					      'LIKE',
					      //'-',
					      //'%',
					      //'MOD',
					      //'NOT',
					      //'!',
					      //'NOT BETWEEN ... AND ...',
					      '!=',
					      '<>',
					      'NOT LIKE',
					      'NOT REGEXP',
					      // `or` operators aren't safe as they can
					      // be used to skip an existing condition
					      // enforcing access to only certain
					      // monitors/events.
					      //'||',
					      //'OR',
					      //'+',
					      'REGEXP',
					      '>>',
					      'RLIKE',
					      //'SOUNDS LIKE',
					      //'*',
					      //'-',
					      //'XOR',
                'IN',
					      );

  public $paramsToFilterOut = array(
    'p', // Used in nginx api rewriting
    'sort',
    'page',
    'limit',
    'token',
    'direction'
  );

	// Check the fields of named parameters against the tables a find() reads,
	// and write each one so MySQL finds exactly one column.
	//
	// $fields maps a model alias to its column names, the queried model first.
	// A bare field that is a column of the queried model is written Model.Field,
	// so a name that is also a column of a joined table (Id, Name) is not
	// ambiguous. Otherwise it must be a column of exactly one joined model
	// (Status, CaptureFPS from Monitor_Status) and is left bare, which MySQL
	// resolves to that table; buildFilter() does not accept an alias with an
	// underscore such as Monitor_Status. A field written Model.Field must be a
	// column of one of the models in $fields. Names in $unqualified are left as
	// they are for the caller to resolve (GroupId; matched exactly, as the
	// caller looks for it). Column names match without regard to case, as in
	// MySQL, and are written as the schema spells them.
	//
	// A field no model has, or a bare field two joined models have and the
	// queried model does not, is a 400 naming the field. It used to reach MySQL
	// as an unknown or ambiguous column and come back as a 500 carrying the SQL
	// error. Parameters buildFilter() skips or rejects are passed through to it.
	public function qualifyFields($namedParams, $fields, $unqualified = array()) {
		if (!$namedParams) {
			return $namedParams;
		}
		reset($fields);
		$model = key($fields);
		$scoped = array();
		foreach ($namedParams as $attribute => $value) {
			$lhs = trim($attribute);
			$matches = NULL;
			if (in_array($lhs, $this->paramsToFilterOut)
				or preg_match('/^(?P<field>[a-z0-9\.]+)(?P<rest>.*)$/is', $lhs, $matches) !== 1) {
				$scoped[$attribute] = $value;
				continue;
			}
			$field = $matches['field'];
			$dot = strrpos($field, '.');
			if ($dot === false) {
				if (in_array($field, $unqualified, true)) {
					$scoped[$attribute] = $value;
					continue;
				}
				$alias = false;
				$column = $field;
			} else {
				$alias = substr($field, 0, $dot);
				$column = substr($field, $dot + 1);
			}
			$found = array();
			foreach ($fields as $name => $columns) {
				if ($alias !== false and strcasecmp($name, $alias)) {
					continue;
				}
				foreach ($columns as $c) {
					if (!strcasecmp($c, $column)) {
						$found[] = ($alias === false and $name != $model) ? $c : $name.'.'.$c;
						break;
					}
				}
				if ($alias === false and $name == $model and count($found)) {
					break;
				}
			}
			if (!count($found)) {
				throw new BadRequestException('Unknown filter field: ' . $field);
			}
			if (count($found) > 1) {
				throw new BadRequestException('Ambiguous filter field: ' . $field);
			}
			$found = $found[0];
			$scoped[$found.$matches['rest']] = $value;
		}
		return $scoped;
	}

	// Build a CakePHP find() condition based on the named parameters
	// that are passed in.
	//
	// $validFields, when given, is the list of field names a caller may filter
	// on. Without it an unknown name is passed straight through into the SQL and
	// surfaces as a PDOException, so a caller asking for a field that does not
	// exist - or one that lives on Monitors rather than the model being queried,
	// such as MonitorName - got an opaque 500 with a stack trace rather than a
	// message naming the field. Callers that have not been given a list keep the
	// old behaviour.
	public function buildFilter($namedParams, $validFields = null) {
		$conditions = array();
		if ($namedParams) {
			foreach ($namedParams as $attribute => $value) {
				// We need to sanitize $attribute to avoid SQL injection.
				$lhs = trim($attribute);
        if ($lhs and in_array($lhs, $this->paramsToFilterOut)) {
          continue;
        }
				$matches = NULL;
				if (preg_match('/^(?P<field>[a-z0-9\.]+)(?P<operator>.+)?$/i', $lhs, $matches) !== 1) {
					throw new BadRequestException('Invalid argument before `:`: ' . $lhs);
				}
				// A purely numeric field name becomes an integer array key in
				// $conditions, which CakePHP 2.x emits as a raw, unescaped SQL
				// fragment rather than a quoted value. Real columns always contain
				// a letter, so refuse an all-digit field. refs GHSA-xqfr-6v9x-cvwc
				if (preg_match('/^[0-9]+$/', $matches['field'])) {
					throw new BadRequestException('Invalid filter field: ' . $lhs);
				}
				$operator = isset($matches['operator']) ? trim($matches['operator']) : '';

				// Only allow operators on our allow list. No operator
				// specified defaults to `=` by cakePHP.
				if ($operator != '' && !in_array($operator, $this->twoOperandSQLOperands)) {
					throw new BadRequestException('Invalid operator: ' . $operator);
				}

				if ($validFields !== null) {
					// A field may be written Model.Field; only the column is checked.
					$field = $matches['field'];
					$bare = (false !== strpos($field, '.'))
						? substr($field, strrpos($field, '.') + 1)
						: $field;
					if (!in_array($bare, $validFields)) {
						throw new BadRequestException('Unknown filter field: ' . $bare);
					}
				}
        if ($operator == 'IS' or $operator == 'IS NOT') {
          // CakePHP only writes IS [NOT] NULL for a null value
          if (!is_string($value) or strcasecmp($value, 'NULL')) {
            throw new BadRequestException('Invalid value for '.$operator.': '.(is_string($value) ? $value : 'array'));
          }
          $value = null;
          $operator = ($operator == 'IS') ? '' : '!=';
        }
        // Only =, != and IN take a list (CakePHP writes IN / NOT IN); a list given to any
        // other operator is a TypeError below or a SQL syntax error.
        if (is_array($value) and $operator != '' and !in_array($operator, array('=', '!=', '<>', 'IN'))) {
          throw new BadRequestException('Invalid value for '.$operator.': array');
        }
        // CakePHP writes a one-element list as Field = (v) unless the key ends in IN, NOT or !=, so
        // Field = and Field <> would come out as "Field = = (v)" and "Field <> = (v)". The bare field
        // and != give IN and NOT IN for any length.
        if (is_array($value) and $operator == '=') {
          $operator = '';
        } else if (is_array($value) and $operator == '<>') {
          $operator = '!=';
        }
        // A list holds plain values; a list inside it would be written into the SQL as the word Array.
        if (is_array($value)) {
          foreach ($value as $term) {
            if (is_array($term)) {
              throw new BadRequestException('Invalid value for '.$matches['field'].': nested array');
            }
          }
        }
        if (in_array($operator, array('REGEXP', 'NOT REGEXP', 'RLIKE')) and is_string($value)) {
          $this->requireValidRegexp($value);
        }
        // NOT LIKE takes the same wildcards as LIKE, so it excludes what LIKE finds.
        if (($operator == 'LIKE' or $operator == 'NOT LIKE') and (false === strpos($value, '%'))) {
          $value = '%'.$value.'%';
        } else if ($operator == 'IN') {
          $raw = $value;
          if (is_string($value)) {
            $trimmed = trim($value);
            if (strlen($trimmed) >= 2 && $trimmed[0] === '(' && substr($trimmed, -1) === ')') {
              $trimmed = substr($trimmed, 1, -1);
            }
            $parts = explode(',', $trimmed);
            $value = array();
            foreach ($parts as $part) {
              $part = trim($part);
              if ($part !== '') {
                $value[] = $part;
              }
            }
          } else if (is_array($value)) {
            $cleaned = array();
            foreach ($value as $part) {
              $part = is_string($part) ? trim($part) : $part;
              if ($part !== '' && $part !== null) {
                $cleaned[] = $part;
              }
            }
            $value = $cleaned;
          }
          if (!count($value)) {
            throw new BadRequestException('Invalid value for IN: ' . (is_string($raw) ? $raw : 'array'));
          }
        }

				$lhs = $matches['field'] . ($operator?' ' . $operator:'');
				// If the named param contains an array, we want to turn it into an IN condition
				// Otherwise, we add it right into the $conditions array
				if (is_array($value)) {
					$array = array();

					foreach ($value as $term) {
						array_push($array, $term);
					}

					$query = array($lhs => $array);
					array_push($conditions, $query);
				} else {
					$conditions[$lhs] = $value;
				}
			}
		}  // end if namedparams

		return $conditions;
	}

	// MySQL refuses a pattern it cannot compile, which came back as a PDOException and a 500. The
	// database that will run the filter is asked first, since the dialects differ.
	protected function requireValidRegexp($pattern) {
		try {
			ConnectionManager::getDataSource('default')->fetchAll('SELECT ? REGEXP ?', array('', $pattern));
		} catch (PDOException $e) {
			$code = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
			if ($code == 1139 or ($code >= 3685 and $code <= 3702) or preg_match('/regexp?|regular expression/i', $e->getMessage())) {
				throw new BadRequestException('Invalid regular expression: ' . $pattern);
			}
			throw $e;
		}
	}
}
?>
