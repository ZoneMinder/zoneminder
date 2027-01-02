<?php
/**
 * Application model for CakePHP.
 *
 * This file is application-wide model file. You can put all
 * application-wide model-related methods here.
 *
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @package       app.Model
 * @since         CakePHP(tm) v 0.2.9
 * @license       https://opensource.org/licenses/mit-license.php MIT License
 */

App::uses('Model', 'Model');

/**
 * Application model for Cake.
 *
 * Add your application-wide methods in the class below, your models
 * will inherit them.
 *
 * @package       app.Model
 */
class AppModel extends Model {

  // A row of a many-to-many list holds the id of the other record, and may hold other columns
  // of the link. CakePHP adds the id of the record being saved, but a link row nested in the
  // row replaced that, and an id in the row made it overwrite whichever link has that id. A
  // request could so link records it has no access to. Keep only plain columns.
  // refs GHSA-vwcj-xwrx-6r6g
  protected function _saveMulti($joined, $id, $db) {
    foreach ($joined as $assoc => $rows) {
      if (!isset($this->hasAndBelongsToMany[$assoc]) or !is_array($rows)) continue;
      $habtm = $this->hasAndBelongsToMany[$assoc];
      list($join) = $this->joinModel($habtm['with']);
      foreach ($rows as $i => $row) {
        if (!is_array($row)) continue;
        if (!isset($row[$habtm['associationForeignKey']]) and isset($row[$join]) and is_array($row[$join])) {
          $row = $row[$join];
        }
        $joined[$assoc][$i] = array();
        foreach ($row as $column => $value) {
          if (is_array($value) or is_object($value) or strtolower($column) == 'id') continue;
          $joined[$assoc][$i][$column] = $value;
        }
      }
    }
    parent::_saveMulti($joined, $id, $db);
  }

  // Columns the model's beforeSave() sets itself, so a null or empty list sent for one is not refused.
  public $serverSetColumns = array();

  // A JSON true counted as 1 for a number column, but false became an empty string, which is not a number.
  // Returns $value, with a boolean written as 1 or 0 when $field is a number column.
  public function booleanAsNumber($field, $value) {
    if (!is_bool($value)) return $value;
    $schema = $this->schema();
    if (isset($schema[$field]) and in_array($schema[$field]['type'], array('integer', 'biginteger', 'tinyinteger', 'smallinteger', 'float', 'decimal'))) {
      return (int)$value;
    }
    return $value;
  }

  // Check numbers, dates, enums and string lengths against the schema so bad input is a validation error, not a 500.
  public function beforeValidate($options = array()) {
    if (empty($this->data[$this->alias])) return true;
    $bits = array('tinyinteger' => 8, 'smallinteger' => 16, 'integer' => 32);
    foreach ($this->schema() as $field => $column) {
      if (!is_array($this->data[$this->alias]) or !array_key_exists($field, $this->data[$this->alias])) continue;
      $value = $this->booleanAsNumber($field, $this->data[$this->alias][$field]);
      $this->data[$this->alias][$field] = $value;
      if (is_array($value) and $value) {
        // Cake would put the word Array in the insert and MySQL would answer with an unknown column.
        $this->invalidate($field, $field.' must be a single value');
        continue;
      }
      if ($value === null or $value === array()) {
        // Cake saves null and an empty list as NULL, which a NOT NULL column refuses with a 500.
        // Cake drops an empty primary key and empty created/modified/updated before the insert, and a
        // server may fill a NOT NULL timestamp with the current time.
        if (isset($column['null']) and !$column['null'] and $column['type'] != 'timestamp' and
            $field != $this->primaryKey and !in_array($field, array('created', 'modified', 'updated')) and
            !in_array($field, $this->serverSetColumns)) {
          $this->invalidate($field, $field.' must not be empty');
        }
        continue;
      }
      if (!is_scalar($value)) continue;
      $type = $column['type'];
      if ($value === '') {
        // Cake sends '' as it is to a NOT NULL column, and MySQL refuses it as a number, a date or an enum.
        // Cake drops an empty primary key and empty created/modified/updated before the insert.
        if ($field != $this->primaryKey and !in_array($field, array('created', 'modified', 'updated')) and
            isset($column['null']) and !$column['null'] and
            (in_array($type, array('integer', 'biginteger', 'tinyinteger', 'smallinteger', 'float', 'decimal', 'datetime', 'timestamp', 'date'))
             or strpos($type, 'enum(') === 0)) {
          $this->invalidate($field, $field.' must not be empty');
        }
        continue;
      }
      $value = (string)$value;
      if (in_array($type, array('integer', 'biginteger', 'tinyinteger', 'smallinteger', 'float', 'decimal'))) {
        if (!is_numeric($value)) {
          $this->invalidate($field, $field.' must be a number');
        } else if (isset($bits[$type]) or ($type == 'biginteger' and !empty($column['unsigned']))) {
          // MySQL refuses a value outside the column's range. mediumint also reads as integer, so only its
          // 32 bit limits are checked.
          $number = round((float)$value);
          if ($type == 'biginteger') {
            $min = 0;
            $max = INF;
          } else if (!empty($column['unsigned'])) {
            $min = 0;
            $max = pow(2, $bits[$type]) - 1;
          } else {
            $min = -pow(2, $bits[$type] - 1);
            $max = pow(2, $bits[$type] - 1) - 1;
          }
          if ($number < $min or $number > $max) {
            $this->invalidate($field, $type == 'biginteger' ? $field.' must not be negative' : $field.' must be between '.$min.' and '.$max);
          }
        } else if ($type == 'decimal' and isset($column['length']) and preg_match('/^(\d+)(?:,(\d+))?$/', (string)$column['length'], $d)) {
          // DECIMAL(M,D) holds M-D digits before the point, and an unsigned column takes no negative value. MySQL refuses both.
          $scale = isset($d[2]) ? (int)$d[2] : 0;
          $limit = pow(10, (int)$d[1] - $scale);
          $number = round((float)$value, $scale);
          $max = number_format($limit - pow(10, -$scale), $scale, '.', '');
          if (!empty($column['unsigned']) and (float)$value < 0) {
            $this->invalidate($field, $field.' must not be negative');
          } else if ($number >= $limit or $number <= -$limit) {
            $this->invalidate($field, $field.' must be between '.(!empty($column['unsigned']) ? '0' : '-'.$max).' and '.$max);
          }
        }
      } else if (in_array($type, array('datetime', 'timestamp', 'date'))) {
        if (!preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2})(?:\.\d+)?)?)?$/', $value, $m)
            or !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
            or (isset($m[4]) and ((int)$m[4] > 23 or (int)$m[5] > 59 or (isset($m[6]) and (int)$m[6] > 59)))) {
          $this->invalidate($field, $field.' must be a date like 2026-01-31 13:45:00');
        }
      } else if ($type == 'string' and !empty($column['length'])) {
        if (mb_strlen($value) > $column['length']) $this->invalidate($field, $field.' must be at most '.$column['length'].' characters');
      } else if ($type == 'boolean') {
        // Cake writes any non-empty value except 0 as 1, so the text "false", "0.0" or "maybe" turned a flag on.
        $word = strtolower($value);
        if ($word === 'true' || $word === 'false') {
          $this->data[$this->alias][$field] = $word === 'true' ? 1 : 0;
        } else if ($value !== '' && $value !== '0' && $value !== '1') {
          $this->invalidate($field, $field.' must be true or false');
        }
      } else if (strpos($type, 'enum(') === 0) {
        preg_match_all("/'((?:[^']|'')*)'/", $type, $m);
        $allowed = array_map(function($v) { return str_replace("''", "'", $v); }, $m[1]);
        if (!in_array(strtolower($value), array_map('strtolower', $allowed), true)) {
          $this->invalidate($field, $field.' must be one of: '.implode(', ', $allowed));
        }
      } else if (strpos($type, 'set(') === 0) {
        // MySQL refuses a SET value with a member that is not in the column's list, so check
        // the member list (or the numeric bitmask it also accepts) instead of getting a 500.
        preg_match_all("/'((?:[^']|'')*)'/", $type, $m);
        $allowed = array_map(function($v) { return str_replace("''", "'", $v); }, $m[1]);
        if (preg_match('/^\d+$/', $value)) {
          if ((float)$value > pow(2, count($allowed)) - 1) {
            $this->invalidate($field, $field.' must be a list of: '.implode(', ', $allowed));
          }
        } else {
          $members = array_map('strtolower', array_map('trim', explode(',', $value)));
          if (count(array_diff($members, array_map('strtolower', $allowed)))) {
            $this->invalidate($field, $field.' must be a list of: '.implode(', ', $allowed));
          }
        }
      }
    }
    return true;
  }
}
