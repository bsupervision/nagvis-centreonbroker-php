<?php
/*****************************************************************************
 *
 * GlobalBackendcentreonbroker.php - backend class for handling object and state
 *                           information stored in the Centreon Broker database.
 *
 * Copyright (c) 2004-2011 NagVis Project (Contact: info@nagvis.org)
 *
 * License:
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License version 2 as
 * published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 675 Mass Ave, Cambridge, MA 02139, USA.
 *
 *****************************************************************************/

/**
 * @author  Maximilien Bersoult <mbersoult@merethis.com>
 * @author  Mathieu Parent <math.parent@gmail.com>
 */
class GlobalBackendcentreonbroker implements GlobalBackendInterface {
    private $_backendId = 0;
    private $_dbname;
    private $_dbuser;
    private $_dbpass;
    private $_dbhost;
    private $_dbport;
    private $_dbinstancename;

    private $_dbh;

    private $_instanceId = 0;

    private static $_validConfig = array(
        'dbhost' => array(
            'must' => 1,
            'editable' => 1,
            'default' => 'localhost',
            'match' => MATCH_STRING_NO_SPACE
        ),
        'dbport' => array(
            'must' => 0,
            'editable' => 1,
            'default' => '3306',
            'match' => MATCH_INTEGER
        ),
        'dbname' => array(
            'must' => 1,
            'editable' => 1,
            'default' => 'centreon_storage',
            'match' => MATCH_STRING_NO_SPACE
        ),
        'dbuser' => array(
            'must' => 1,
            'editable' => 1,
            'default' => 'centreon',
            'match' => MATCH_STRING_NO_SPACE
        ),
        'dbpass' => array(
            'must' => 0,
            'editable' => 1,
            'default' => '',
            'match' => MATCH_ALL
        ),
        'dbinstancename' => array(
            'must' => 0,
            'editable' => 1,
            'default' => '',
            'match' => MATCH_STRING_NO_SPACE
        )
    );

    /**
     * Constructor
     *
     * @author Maximilien Bersoult <mbersoult@merethis.com>
     * @param int $backendId The backend ID
     */
    public function __construct($backendId) {
        $this->_backendId = $backendId;

        $this->_dbname = cfg('backend_'.$backendId, 'dbname');
        $this->_dbuser = cfg('backend_'.$backendId, 'dbuser');
        $this->_dbpass = cfg('backend_'.$backendId, 'dbpass');
        $this->_dbhost = cfg('backend_'.$backendId, 'dbhost');
        $this->_dbport = cfg('backend_'.$backendId, 'dbport');
        $this->_dbinstancename = cfg('backend_'.$backendId, 'dbinstancename');

        $this->connectToDb();
        if (cfg('global', 'only_permitted_objects')) {
            throw new BackendException('Centreon Broker PHP does not implement per-user object filtering');
        }
        if ($this->_dbinstancename !== '' && $this->_dbinstancename !== null) {
            $this->loadInstanceId();
        }
    }

    /**
     * Return the valid config for this backend
     *
     * @author Maximilien Bersoult <mbersoult@merethis.com>
     * @return array
     */
    static public function getValidConfig() {
        return self::$_validConfig;
    }

    /**
     * Get the list of objects
     *
     * @author Maximilien Bersoult <mbersoult@merethis.com>
     * @param string $type The object type
     * @param string $name1Pattern The object name (host name or hostgroup name or servicegroup name)
     * @param string $name2Pattern Service name for a object type service
     * @return array
     * @throws BackendException *
     */
    public function getObjects($type, $name1Pattern = '', $name2Pattern = '') {
        $sources = [
            'host' => ['hosts h', 'h.name', "''"],
            'service' => ['hosts h JOIN services s ON s.host_id=h.host_id AND s.enabled=1',
                          'h.name', 's.description'],
            'hostgroup' => ['hosts h JOIN hosts_hostgroups m ON m.host_id=h.host_id
                             JOIN hostgroups g ON g.hostgroup_id=m.hostgroup_id', 'g.name', "''"],
            'servicegroup' => ['hosts h JOIN services s ON s.host_id=h.host_id AND s.enabled=1
                                JOIN services_servicegroups m ON m.host_id=s.host_id AND m.service_id=s.service_id
                                JOIN servicegroups g ON g.servicegroup_id=m.servicegroup_id', 'g.name', "''"],
        ];
        if (!isset($sources[$type])) {
            return [];
        }
        [$from, $first, $second] = $sources[$type];
        $sql = "SELECT DISTINCT $first AS name1, $second AS name2 FROM $from WHERE h.enabled=1";
        $params = [];
        if ($this->_instanceId) {
            $sql .= ' AND h.instance_id=?';
            $params[] = $this->_instanceId;
        }
        if ($name1Pattern !== '') {
            $sql .= " AND $first=?";
            $params[] = $name1Pattern;
        }
        if ($type === 'service' && $name2Pattern !== '') {
            $sql .= ' AND s.description=?';
            $params[] = $name2Pattern;
        }
        try {
            $stmt = $this->_dbh->prepare($sql . ' ORDER BY name1, name2');
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            throw new BackendException($e->getMessage());
        }
    }

    /**
     * Get host state object
     *
     * @param type $objects
     * @param type $options
     * @param type $filters
     * @return array
     */
    public function getHostState($objects, $options, $filters) {
        $queryGetHostState = 'SELECT
            h.host_id,
            h.alias,
            h.name,
            h.address,
            h.statusmap_image,
            h.notes,
            h.check_command,
            h.perfdata,
            h.last_check,
            h.next_check,
            h.state_type,
            h.check_attempt as current_check_attempt,
            h.max_check_attempts,
            h.last_state_change,
            h.last_hard_state,
            h.last_hard_state_change,
            h.checked as has_been_checked,
            h.scheduled_downtime_depth,
            h.state as current_state,
            h.output,
            h.acknowledged as problem_has_been_acknowledged,
            d.start_time as downtime_start,
            d.end_time as downtime_end,
            d.author as downtime_author,
            d.comment_data as downtime_data
            FROM hosts h
            LEFT JOIN downtimes d ON d.downtime_id = (
                SELECT MAX(dt.downtime_id) FROM downtimes dt
                WHERE dt.host_id=h.host_id AND COALESCE(dt.service_id,0)=0
                  AND COALESCE(dt.cancelled,0)=0 AND COALESCE(dt.deletion_time,0)=0
                  AND dt.start_time <= UNIX_TIMESTAMP() AND dt.end_time > UNIX_TIMESTAMP()
            )
            WHERE h.enabled = 1 AND (%s)';
        if ($this->_instanceId != 0) {
            $queryGetHostState .= ' AND h.instance_id = ' . $this->_instanceId;
        }
        $queryGetHostState = sprintf($queryGetHostState, $this->parseFilter($objects, $filters));

        try {
            $stmt = $this->_dbh->query($queryGetHostState);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettingHostState', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        $arrReturn = array();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $variables = $this->customVariables($rows, false);
        foreach ($rows as $row) {
            $customVars = $variables[$row['host_id']][0] ?? [];
            /* Modifiy for downtime */
            if (false === isset($row['downtime_start']) || '' === $row['downtime_start']) {
                $row['downtime_start'] = null;
                $row['downtime_end'] = null;
                $row['downtime_author'] = null;
                $row['downtime_data'] = null;

            }
            $in_downtime = (int) $row['scheduled_downtime_depth'] > 0;
            /* Modify state */
            /* Only Hard */
            if ($options & 1) {
                if ($row['state_type'] == '0') {
                    $row['current_state'] = $row['last_hard_state'];
                }
            }
            /* Unchecked state */
            if ($row['has_been_checked'] == '0' || $row['current_state'] == '') {
                $pending = array_fill(0, EXT_STATE_SIZE, null);
                $pending[STATE] = UNCHECKED;
                $pending[OUTPUT] = l('hostIsPending', ['HOST' => $row['name']]);
                $pending[CUSTOM_VARS] = $customVars;
                $arrReturn[$row['name']] = $pending;
                continue;
            } else {
                switch ($row['current_state']) {
                    case '0':
                        $state = UP;
                        break;
                    case '1':
                        $state = DOWN;
                        break;
                    case '2':
                        $state = UNREACHABLE;
                        break;
                    case '3':
                        $state = UNKNOWN;
                        break;
                    default:
                        $state = UNKNOWN;
                        $row['output'] = 'GlobalBackendcentreonbroker::getHostState: Undefined state!';
                        break;
                }
            }
            $arrReturn[$row['name']] = Array(
                $state,
                $row['output'],  // output
                $row['problem_has_been_acknowledged'],
                $in_downtime,
                0, // staleness
                $row['state_type'],  // state type
                $row['current_check_attempt'],  // current attempt
                $row['max_check_attempts'], // max attempts
                $row['last_check'],  // last check
                $row['next_check'],  // next check
                $row['last_hard_state_change'], // last hard state change
                $row['last_state_change'], // last state change
                $row['perfdata'], // perfdata
                $row['name'],  // display name
                $row['alias'], // alias
                $row['address'],  // address
                $row['notes'],  // notes
                $row['check_command'], // check command
                $customVars, // Custom vars
                $row['downtime_author'], // downtime author
                $row['downtime_data'], // downtime comment
                $row['downtime_start'], // downtime start
                $row['downtime_end'], // downtime end
            );
        }
        return $arrReturn;
    }

    public function getServiceState($objects, $options, $filters) {
        $queryGetServiceState = 'SELECT
            h.host_id,
            h.name,
            h.address,
            s.service_id,
            s.checked as has_been_checked,
            s.scheduled_downtime_depth,
            s.description as service_description,
            s.display_name,
            s.display_name as alias,
            s.notes,
            s.check_command,
            s.perfdata,
            s.output,
            s.state as current_state,
            s.last_check,
            s.next_check,
            s.state_type,
            s.check_attempt as current_check_attempt,
            s.max_check_attempts,
            s.last_state_change,
            s.last_hard_state,
            s.last_hard_state_change,
            (COALESCE(s.acknowledged, 0) OR COALESCE(h.acknowledged, 0)) as problem_has_been_acknowledged,
            d.start_time as downtime_start,
            d.end_time as downtime_end,
            d.author as downtime_author,
            d.comment_data as downtime_data
            FROM services s
            LEFT JOIN hosts h
                ON s.host_id=h.host_id
            LEFT JOIN downtimes d ON d.downtime_id = (
                SELECT MAX(dt.downtime_id) FROM downtimes dt
                WHERE dt.host_id=h.host_id AND dt.service_id=s.service_id
                  AND COALESCE(dt.cancelled,0)=0 AND COALESCE(dt.deletion_time,0)=0
                  AND dt.start_time <= UNIX_TIMESTAMP() AND dt.end_time > UNIX_TIMESTAMP()
            )
            WHERE s.host_id = h.host_id AND s.enabled = 1 AND h.enabled = 1
               AND (%s)';
        if ($this->_instanceId != 0) {
            $queryGetServiceState .= ' AND h.instance_id = ' . $this->_instanceId;
        }
        $queryGetServiceState = sprintf($queryGetServiceState, $this->parseFilter($objects, $filters));

        try {
            $stmt = $this->_dbh->query($queryGetServiceState);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettingServiceState', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        $listStates = array();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $variables = $this->customVariables($rows, true);
        foreach ($rows as $row) {
            $customVars = $variables[$row['host_id']][$row['service_id']] ?? [];
            /* Define key */
            $specific = false;
            $key = $row['name'];
            if (isset($objects[$key . '~~' . $row['service_description']])) {
                $key = $key . '~~' . $row['service_description'];
                $specific = true;
            }
            /* Modifiy for downtime */
            if (false === isset($row['downtime_start']) || '' === $row['downtime_start']) {
                $row['downtime_start'] = null;
                $row['downtime_end'] = null;
                $row['downtime_author'] = null;
                $row['downtime_data'] = null;

            }
            $in_downtime = (int) $row['scheduled_downtime_depth'] > 0;
            /* Modify state */
            /* Only Hard */
            if ($options & 1) {
                if ($row['state_type'] == '0') {
                    $row['current_state'] = $row['last_hard_state'];
                }
            }
            /* Unchecked state */
            if ($row['has_been_checked'] == '0' || $row['current_state'] == '') {
                $svc = array_fill(0, EXT_STATE_SIZE, null);
                $svc[DESCRIPTION] = $row['service_description'];
                $svc[DISPLAY_NAME] = $row['display_name'];
                $svc[CUSTOM_VARS] = $customVars;
                $svc[STATE]  = PENDING;
                $svc[OUTPUT] = l('serviceNotChecked', Array('SERVICE' => $row['service_description']));
            } else {
                switch ($row['current_state']) {
                    case '0':
                        $state = OK;
                        break;
                    case '1':
                        $state = WARNING;
                        break;
                    case '2':
                        $state = CRITICAL;
                        break;
                    case '3':
                        $state = UNKNOWN;
                        break;
                    default:
                        $state = UNKNOWN;
                        $row['output'] = 'GlobalBackendcentreonbroker::getHostState: Undefined state!';
                        break;
                }
                $svc = array(
                    $state,
                    $row['output'],  // output
                    $row['problem_has_been_acknowledged'],
                    $in_downtime,
                    0, // staleness
                    $row['state_type'],  // state type
                    $row['current_check_attempt'],  // current attempt
                    $row['max_check_attempts'], // max attempts
                    $row['last_check'],  // last check
                    $row['next_check'],  // next check
                    $row['last_hard_state_change'], // last hard state change
                    $row['last_state_change'], // last state change
                    $row['perfdata'], // perfdata
                    $row['display_name'],  // display name
                    $row['alias'], // alias
                    $row['address'],  // address
                    $row['notes'],  // notes
                    $row['check_command'], // check command
                    $customVars, // Custom vars
                    $row['downtime_author'], // downtime author
                    $row['downtime_data'], // downtime comment
                    $row['downtime_start'], // downtime start
                    $row['downtime_end'], // downtime end
                    $row['service_description'], // descr
                );
            }
            if ($specific) {
                $listStates[$key] = $svc;
            } else {
                if (!isset($listStates[$key])) {
                    $listStates[$key] = array();
                }
                $listStates[$key][] = $svc;
            }
        }
        return $listStates;
    }

    public function getHostMemberCounts($objects, $options, $filters) {
        if($options & 1) {
            $stateAttr = 'IF((s.state_type = 0), s.last_hard_state, s.state)';
        } else {
            $stateAttr = 's.state';
        }
        $queryCount = 'SELECT
            h.name,
            h.alias,
            SUM(IF(s.checked=0,1,0)) AS pending,
            SUM(IF(('.$stateAttr.'=0 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND h.scheduled_downtime_depth=0),1,0)) AS ok,
            SUM(IF(('.$stateAttr.'=0 AND s.checked!=0 AND (s.scheduled_downtime_depth!=0 OR h.scheduled_downtime_depth!=0)),1,0)) AS ok_downtime,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND h.scheduled_downtime_depth=0 AND s.acknowledged=0 AND h.acknowledged=0),1,0)) AS warning,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND (s.scheduled_downtime_depth!=0 OR h.scheduled_downtime_depth!=0)),1,0)) AS warning_downtime,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND (s.acknowledged=1 OR h.acknowledged=1)),1,0)) AS warning_ack,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND h.scheduled_downtime_depth=0) AND s.acknowledged=0 AND h.acknowledged=0,1,0)) AS critical,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND (s.scheduled_downtime_depth!=0 OR h.scheduled_downtime_depth!=0)),1,0)) AS critical_downtime,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND (s.acknowledged=1 OR h.acknowledged=1)),1,0)) AS critical_ack,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND h.scheduled_downtime_depth=0 AND s.acknowledged=0 AND h.acknowledged=0),1,0)) AS unknown,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND (s.scheduled_downtime_depth!=0 OR h.scheduled_downtime_depth!=0)),1,0)) AS unknown_downtime,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND (s.acknowledged=1 OR h.acknowledged=1)),1,0)) AS unknown_ack
            FROM hosts h, services s
            WHERE h.host_id = s.host_id AND h.enabled = 1 AND s.enabled = 1
                AND (%s)';
        if ($this->_instanceId != 0) {
            $queryCount .= ' AND h.instance_id = ' . $this->_instanceId;
        }
        $queryCount .= ' GROUP BY h.name';
        $queryCount = sprintf($queryCount, $this->parseFilter($objects, $filters));

        try {
            $stmt = $this->_dbh->query($queryCount);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettingHostStateCount', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        $counts = array();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $counts[$row['name']] = array(
                //'details' => array(ALIAS => $row['alias']),
                'counts' => array(
                    PENDING => array(
                        'normal' => intval($row['pending']),
                    ),
                    OK => array(
                        'normal'   => intval($row['ok']),
                        'downtime' => intval($row['ok_downtime']),
                    ),
                    WARNING => array(
                        'normal'   => intval($row['warning']),
                        'ack'      => intval($row['warning_ack']),
                        'downtime' => intval($row['warning_downtime']),
                    ),
                    CRITICAL => array(
                        'normal'   => intval($row['critical']),
                        'ack'      => intval($row['critical_ack']),
                        'downtime' => intval($row['critical_downtime']),
                    ),
                    UNKNOWN => array(
                        'normal'   => intval($row['unknown']),
                        'ack'      => intval($row['unknown_ack']),
                        'downtime' => intval($row['unknown_downtime']),
                    )
                )
            );
        }
        return $counts;
    }

    public function getHostgroupStateCounts($objects, $options, $filters) {
        if($options & 1) {
            $stateAttr = 'IF((h.state_type = 0), h.last_hard_state, h.state)';
        } else {
            $stateAttr = 'h.state';
        }
        $queryCount = 'SELECT
            hg.name,
            hg.name AS alias,
            SUM(IF(h.checked=0,1,0)) AS unchecked,
            SUM(IF(('.$stateAttr.'=0 AND h.checked!=0 AND h.scheduled_downtime_depth=0),1,0)) AS up,
            SUM(IF(('.$stateAttr.'=0 AND h.checked!=0 AND h.scheduled_downtime_depth!=0),1,0)) AS up_downtime,
            SUM(IF(('.$stateAttr.'=1 AND h.checked!=0 AND h.scheduled_downtime_depth=0 AND h.acknowledged=0),1,0)) AS down,
            SUM(IF(('.$stateAttr.'=1 AND h.checked!=0 AND h.scheduled_downtime_depth!=0),1,0)) AS down_downtime,
            SUM(IF(('.$stateAttr.'=1 AND h.checked!=0 AND h.acknowledged=1),1,0)) AS down_ack,
            SUM(IF(('.$stateAttr.'=2 AND h.checked!=0 AND h.scheduled_downtime_depth=0 AND h.acknowledged=0),1,0)) AS unreachable,
            SUM(IF(('.$stateAttr.'=2 AND h.checked!=0 AND h.scheduled_downtime_depth!=0),1,0)) AS unreachable_downtime,
            SUM(IF(('.$stateAttr.'=2 AND h.checked!=0 AND h.acknowledged=1),1,0)) AS unreachable_ack,
            SUM(IF(('.$stateAttr.'=3 AND h.checked!=0 AND h.scheduled_downtime_depth=0 AND h.acknowledged=0),1,0)) AS unknown,
            SUM(IF(('.$stateAttr.'=3 AND h.checked!=0 AND h.scheduled_downtime_depth!=0),1,0)) AS unknown_downtime,
            SUM(IF(('.$stateAttr.'=3 AND h.checked!=0 AND h.acknowledged=1),1,0)) AS unknown_ack
            FROM hostgroups hg, hosts_hostgroups hhg, hosts h
            WHERE hhg.hostgroup_id = hg.hostgroup_id
                AND hhg.host_id = h.host_id
                AND h.enabled = 1
                AND (%s)';
        if ($this->_instanceId != 0) {
            $queryCount .= ' AND h.instance_id = ' . $this->_instanceId;
        }
        $queryCount .= ' GROUP BY hg.name';
        $queryCount = sprintf($queryCount, $this->parseFilter($objects, $filters, 'hg'));

        try {
            $stmt = $this->_dbh->query($queryCount);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettinggetHostgroupStateCounts', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        $counts = array();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $counts[$row['name']] = array(
                'details' => array(ALIAS => $row['alias']),
                'counts' => array(
                    UNCHECKED => array(
                        'normal'    => intval($row['unchecked']),
                    ),
                    UP => array(
                        'normal'    => intval($row['up']),
                        'downtime'  => intval($row['up_downtime']),
                    ),
                    DOWN => array(
                        'normal'    => intval($row['down']),
                        'ack'       => intval($row['down_ack']),
                        'downtime'  => intval($row['down_downtime']),
                    ),
                    UNREACHABLE => array(
                        'normal'    => intval($row['unreachable']),
                        'ack'       => intval($row['unreachable_ack']),
                        'downtime'  => intval($row['unreachable_downtime']),
                    )
                )
            );
        }
        if ($options & 2) {
            return $counts;
        }

        if ($options & 1) {
            $stateAttr = 'IF((s.state_type = 0), s.last_hard_state, s.state)';
        } else {
            $stateAttr = 's.state';
        }
        $queryCount = 'SELECT
            hg.name,
            hg.name AS alias,
            SUM(IF(s.checked=0,1,0)) AS pending,
            SUM(IF(('.$stateAttr.'=0 AND s.checked!=0 AND s.scheduled_downtime_depth=0),1,0)) AS ok,
            SUM(IF(('.$stateAttr.'=0 AND s.checked!=0 AND s.scheduled_downtime_depth!=0),1,0)) AS ok_downtime,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND s.acknowledged=0),1,0)) AS warning,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND s.scheduled_downtime_depth!=0),1,0)) AS warning_downtime,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND s.acknowledged=1),1,0)) AS warning_ack,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND s.acknowledged=0),1,0)) AS critical,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND s.scheduled_downtime_depth!=0),1,0)) AS critical_downtime,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND s.acknowledged=1),1,0)) AS critical_ack,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND s.acknowledged=0),1,0)) AS unknown,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND s.scheduled_downtime_depth!=0),1,0)) AS unknown_downtime,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND s.acknowledged=1),1,0)) AS unknown_ack
            FROM hostgroups hg, hosts_hostgroups hhg, services s, hosts h
            WHERE hhg.hostgroup_id = hg.hostgroup_id
                AND hhg.host_id = s.host_id
                AND hhg.host_id = h.host_id
                AND h.enabled = 1
                AND s.enabled = 1
                AND (%s)';
        if ($this->_instanceId != 0) {
            $queryCount .= ' AND h.instance_id = ' . $this->_instanceId;
        }
        $queryCount .= ' GROUP BY hg.name';
        $queryCount = sprintf($queryCount, $this->parseFilter($objects, $filters, 'hg'));

        try {
            $stmt = $this->_dbh->query($queryCount);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettinggetHostgroupStateCounts', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $counts[$row['name']]['counts'][PENDING]['normal']    = intval($row['pending']);
            $counts[$row['name']]['counts'][OK]['normal']         = intval($row['ok']);
            $counts[$row['name']]['counts'][OK]['downtime']       = intval($row['ok_downtime']);
            $counts[$row['name']]['counts'][WARNING]['normal']    = intval($row['warning']);
            $counts[$row['name']]['counts'][WARNING]['ack']       = intval($row['warning_ack']);
            $counts[$row['name']]['counts'][WARNING]['downtime']  = intval($row['warning_downtime']);
            $counts[$row['name']]['counts'][CRITICAL]['normal']   = intval($row['critical']);
            $counts[$row['name']]['counts'][CRITICAL]['ack']      = intval($row['critical_ack']);
            $counts[$row['name']]['counts'][CRITICAL]['downtime'] = intval($row['critical_downtime']);
            $counts[$row['name']]['counts'][UNKNOWN]['normal']    = intval($row['unknown']);
            $counts[$row['name']]['counts'][UNKNOWN]['ack']       = intval($row['unknown_ack']);
            $counts[$row['name']]['counts'][UNKNOWN]['downtime']  = intval($row['unknown_downtime']);
        }
        return $counts;
    }

    public function getServicegroupStateCounts($objects, $options, $filters) {
        if($options & 1) {
            $stateAttr = 'IF((s.state_type = 0), s.last_hard_state, s.state)';
        } else {
            $stateAttr = 's.state';
        }
        $queryCount = 'SELECT
            sg.name,
            sg.name AS alias,
            SUM(IF(s.checked=0,1,0)) AS pending,
            SUM(IF(('.$stateAttr.'=0 AND s.checked!=0 AND s.scheduled_downtime_depth=0),1,0)) AS ok,
            SUM(IF(('.$stateAttr.'=0 AND s.checked!=0 AND s.scheduled_downtime_depth!=0),1,0)) AS ok_downtime,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND s.acknowledged=0),1,0)) AS warning,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND s.scheduled_downtime_depth!=0),1,0)) AS warning_downtime,
            SUM(IF(('.$stateAttr.'=1 AND s.checked!=0 AND s.acknowledged=1),1,0)) AS warning_ack,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND s.acknowledged=0),1,0)) AS critical,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND s.scheduled_downtime_depth!=0),1,0)) AS critical_downtime,
            SUM(IF(('.$stateAttr.'=2 AND s.checked!=0 AND s.acknowledged=1),1,0)) AS critical_ack,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND s.scheduled_downtime_depth=0 AND s.acknowledged=0),1,0)) AS unknown,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND s.scheduled_downtime_depth!=0),1,0)) AS unknown_downtime,
            SUM(IF(('.$stateAttr.'=3 AND s.checked!=0 AND s.acknowledged=1),1,0)) AS unknown_ack
            FROM servicegroups sg, services_servicegroups ssg, services s, hosts h
            WHERE ssg.servicegroup_id = sg.servicegroup_id
                AND ssg.host_id = s.host_id AND ssg.service_id = s.service_id
                AND s.enabled = 1
                AND h.host_id = s.host_id AND h.enabled = 1 AND (%s)';
        if ($this->_instanceId) {
            $queryCount .= ' AND h.instance_id = ' . $this->_instanceId;
        }
        $queryCount .= ' GROUP BY sg.name';
        $queryCount = sprintf($queryCount, $this->parseFilter($objects, $filters, 'sg'));

        try {
            $stmt = $this->_dbh->query($queryCount);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettingServicegroupStateCounts', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        $counts = array();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $counts[$row['name']] = array(
                'details' => array(ALIAS => $row['alias']),
                'counts' => array(
                    PENDING => array(
                        'normal'   => intval($row['pending']),
                    ),
                    OK => array(
                        'normal'   => intval($row['ok']),
                        'downtime' => intval($row['ok_downtime']),
                    ),
                    WARNING => array(
                        'normal'   => intval($row['warning']),
                        'ack'      => intval($row['warning_ack']),
                        'downtime' => intval($row['warning_downtime']),
                    ),
                    CRITICAL => array(
                        'normal'   => intval($row['critical']),
                        'ack'      => intval($row['critical_ack']),
                        'downtime' => intval($row['critical_downtime']),
                    ),
                    UNKNOWN => array(
                        'normal'   => intval($row['unknown']),
                        'ack'      => intval($row['unknown_ack']),
                        'downtime' => intval($row['unknown_downtime']),
                    )
                )
            );
        }

        return $counts;
    }

    public function getHostNamesWithNoParent() {
        $queryNoParents = 'SELECT name
            FROM hosts
            WHERE enabled = 1 AND host_id NOT IN (SELECT child_id
                    FROM hosts_hosts_parents)';
        if ($this->_instanceId != 0) {
            $queryNoParents .= ' AND instance_id = ' . $this->_instanceId;
        }

        try {
            $stmt = $this->_dbh->query($queryNoParents);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettingHostNamesWithNoParent', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        $noParents = array();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $noParents[] = $row['name'];
        }
        return $noParents;
    }

    public function getDirectChildNamesByHostName($hostname) {
        $queryGetChilds = 'SELECT h.name
            FROM hosts h, hosts_hosts_parents hp
            WHERE h.host_id = hp.child_id
                AND h.enabled = 1
                AND hp.parent_id IN (SELECT host_id
                    FROM hosts
                    WHERE name = %s)';
        if ($this->_instanceId != 0) {
            $queryGetChilds .= ' AND h.instance_id = ' . $this->_instanceId;
        }
        $queryGetChilds = sprintf($queryGetChilds, $this->_dbh->quote($hostname));

        try {
            $stmt = $this->_dbh->query($queryGetChilds);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettingDirectChildNamesByHostName', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        $childs = array();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $childs[] = $row['name'];
        }
        return $childs;
    }

    public function getDirectParentNamesByHostName($hostname) {
        $queryGetParents = 'SELECT h.name
            FROM hosts h, hosts_hosts_parents hp
            WHERE h.host_id = hp.parent_id
                AND h.enabled = 1
                AND hp.child_id IN (SELECT host_id
                    FROM hosts
                    WHERE name = %s)';
        if ($this->_instanceId != 0) {
            $queryGetParents .= ' AND h.instance_id = ' . $this->_instanceId;
        }
        $queryGetParents = sprintf($queryGetParents, $this->_dbh->quote($hostname));

        try {
            $stmt = $this->_dbh->query($queryGetParents);
        } catch (PDOException $e) {
            throw new BackendException(l('errorGettingDirectParentNamesByHostName', array('BACKENDID' => $this->_backendId, 'ERROR' => $e->getMessage())));
        }

        $parents = array();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $parents[] = $row['name'];
        }
        return $parents;
    }

    /** Resolve a NagVis click using the same read-only connection and poller as the map. */
    public function resourcesUrl($type, $name, $service = null)
    {
        $base = '/centreon/monitoring/resources';
        if (in_array($type, ['dyngroup', 'aggr'], true)) {
            // These NagVis objects have no corresponding Centreon resource ID.
            $criteria = ['name' => 'search', 'value' => $name];
            return $base . '?filter=' . rawurlencode(json_encode(['criterias' => [$criteria]], JSON_THROW_ON_ERROR));
        }

        $sql = [
            'host' => 'SELECT h.host_id FROM hosts h WHERE h.enabled=1 AND h.name=?',
            'service' => 'SELECT h.host_id, s.service_id FROM hosts h JOIN services s ON s.host_id=h.host_id
                          WHERE h.enabled=1 AND s.enabled=1 AND h.name=? AND s.description=?',
            'hostgroup' => 'SELECT DISTINCT g.hostgroup_id AS id FROM hostgroups g
                            JOIN hosts_hostgroups m ON m.hostgroup_id=g.hostgroup_id
                            JOIN hosts h ON h.host_id=m.host_id WHERE h.enabled=1 AND g.name=?',
            'servicegroup' => 'SELECT DISTINCT g.servicegroup_id AS id FROM servicegroups g
                               JOIN services_servicegroups m ON m.servicegroup_id=g.servicegroup_id
                               JOIN services s ON s.host_id=m.host_id AND s.service_id=m.service_id
                               JOIN hosts h ON h.host_id=s.host_id WHERE h.enabled=1 AND s.enabled=1 AND g.name=?',
        ];
        if (!isset($sql[$type])) {
            throw new InvalidArgumentException('Type inconnu');
        }
        $query = $sql[$type];
        $params = $type === 'service' ? [$name, $service] : [$name];
        if ($this->_instanceId) {
            $query .= ' AND h.instance_id=?';
            $params[] = $this->_instanceId;
        }
        $stmt = $this->_dbh->prepare($query . ' LIMIT 2');
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            return null;
        }
        $row = $rows[0];
        if (isset($row['id'])) {
            $criteria = ['name' => $type === 'hostgroup' ? 'host_groups' : 'service_groups',
                         'value' => [['id' => (int) $row['id'], 'name' => $name]]];
            return $base . '?filter=' . rawurlencode(json_encode(['criterias' => [$criteria]], JSON_THROW_ON_ERROR));
        }

        $id = (int) $row['host_id'];
        $search = 'h.name:' . $this->resourceNamePattern($name);
        $uuid = 'h' . $id;
        $endpoint = '/centreon/api/latest/monitoring/resources/hosts/' . $id;
        if ($type === 'service') {
            $id = (int) $row['service_id'];
            $uuid .= '-s' . $id;
            $endpoint .= '/services/' . $id;
            $search .= ' s.description:' . $this->resourceNamePattern($service);
        }
        $details = ['id' => $id, 'uuid' => $uuid, 'tab' => 'details', 'resourcesDetailsEndpoint' => $endpoint];
        $filter = ['criterias' => [['name' => 'search', 'value' => $search]]];
        return $base . '?' . http_build_query([
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'filter' => json_encode($filter, JSON_THROW_ON_ERROR),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private function resourceNamePattern($name)
    {
        // Centreon separates search terms on whitespace and alternatives on commas.
        $literal = preg_replace_callback('/[\s,]/u', static function ($match) {
            return sprintf('\\x{%X}', mb_ord($match[0], 'UTF-8'));
        }, preg_quote($name));
        return '^' . $literal . '$';
    }

    private function customVariables($rows, $services)
    {
        $variables = [];
        foreach (array_chunk($rows, 250) as $batch) {
            $params = [];
            foreach ($batch as $row) {
                $params[] = $row['host_id'];
                if ($services) {
                    $params[] = $row['service_id'];
                }
            }
            $slots = implode(',', array_fill(0, count($batch), $services ? '(?,?)' : '?'));
            $filter = $services ? "(host_id, service_id) IN ($slots)"
                                : "host_id IN ($slots) AND (service_id IS NULL OR service_id=0)";
            try {
                $stmt = $this->_dbh->prepare("SELECT host_id, service_id, name, value
                    FROM customvariables WHERE $filter AND name IS NOT NULL ORDER BY customvariable_id");
                $stmt->execute($params);
                while ($var = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $name = ltrim($var['name'], '_');
                    $variables[$var['host_id']][$var['service_id'] ?? 0][$name] = $var['value'] ?? '';
                }
            } catch (PDOException $e) {
                throw new BackendException($e->getMessage());
            }
        }
        return $variables;
    }

    private function parseFilter($objects, $filters, $tableAlias = 'h') {
        $listKeys = array(
            'host_name',
            'host_groups',
            'service_groups',
            'hostgroup_name',
            'group_name',
            'groups',
            'servicegroup_name',
            'service_description'
        );
        $allFilters = array();
        foreach ($objects as $object) {
            $objFilters = array();
            /* Filters */
            foreach ($filters as $filter) {
                if (false === in_array($filter['key'], $listKeys)) {
                    throw new BackendException('Invalid filter key ('.$filter['key'].')');
                }
                if ($filter['key'] === 'host_groups' && $tableAlias === 'h') {
                    $objFilters[] = 'EXISTS (SELECT 1 FROM hosts_hostgroups m JOIN hostgroups g
                        ON g.hostgroup_id=m.hostgroup_id WHERE m.host_id=h.host_id AND g.name='
                        . $this->_dbh->quote($object[0]->getName()) . ')';
                    continue;
                }
                if ($filter['key'] === 'service_groups' && $tableAlias === 'h') {
                    $objFilters[] = 'EXISTS (SELECT 1 FROM services_servicegroups m JOIN servicegroups g
                        ON g.servicegroup_id=m.servicegroup_id WHERE m.host_id=s.host_id
                        AND m.service_id=s.service_id AND g.name=' . $this->_dbh->quote($object[0]->getName()) . ')';
                    continue;
                }
                if (!in_array($filter['op'], ['=', '>='], true)) {
                    throw new BackendException('Unsupported Centreon filter operator');
                }
                if ($filter['key'] == 'service_description') {
                    $key = 's.description';
                    $val = $object[0]->getServiceDescription();
                } else {
                    $key = $tableAlias . '.name';
                    $val = $object[0]->getName();
                }
                $objFilters[] = $key . ' = ' . $this->_dbh->quote($val);
            }


            $allFilters[] = join(' AND ', $objFilters);
        }
        return $allFilters ? join(' OR ', $allFilters) : '0=1';
    }

    /**
     * Connection to the Centreon Broker database
     *
     * @author Maximilien Bersoult <mbersoult@merethis.com>
     * @throws BackendConnectionProblem
     */
    private function connectToDb() {
        if (!extension_loaded('pdo_mysql')) {
            throw new BackendConnectionProblem('PHP extension pdo_mysql is required');
        }
        $fullhost = 'host=' . $this->_dbhost;
        if ('' != $this->_dbport) {
            $fullhost .= ';port=' . $this->_dbport;
        }
        if ('' != $this->_dbname) {
            $fullhost .= ';dbname=' . $this->_dbname;
        }
        try {
            $this->_dbh = new PDO('mysql:' . $fullhost . ';charset=utf8mb4', $this->_dbuser, $this->_dbpass);
            $this->_dbh->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $e) {
            throw new BackendConnectionProblem(l('errorConnectingMySQL', Array('BACKENDID' => $this->_backendId,'MYSQLERR' => $e->getMessage())));
        }
    }

    /**
     * Load the instance id
     *
     * @author Maximilien Bersoult <mbersoult@merethis.com>
     * @throws BackendException
     */
    private function loadInstanceId() {
        try {
            $stmt = $this->_dbh->prepare("SELECT instance_id
                            FROM instances
                            WHERE name = :name");
            $stmt->bindParam(':name', $this->_dbinstancename, PDO::PARAM_STR);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e ) {
            throw new BackendException($e->getMessage());
        }

        if (!$row) {
            throw new BackendException('Unknown Centreon poller: ' . $this->_dbinstancename);
        }
        $this->_instanceId = (int) $row['instance_id'];
    }
}
