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
}
