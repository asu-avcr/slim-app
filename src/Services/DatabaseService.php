<?php

namespace SlimApp\Services;

use Doctrine\DBAL\DriverManager;



class DatabaseService extends AbstractService
// DatabaseService connects to a backing database (supports MySql trough mysqli driver) and
// provides methods to access the database using Doctrine\DBAL framework.
{
    const CONFIG_SCHEMA = 'schemas/database.json';

    protected $db;

    public function initialize() 
    {
        $connectionParams = [
            'driver' => $this->config->get('driver'),
            'host' => $this->config->get('host'),
            'dbname' => $this->config->get('dbname'),
            'user' => $this->config->get('user'),
            'password' => $this->config->get('password'),
        ];

        if (($this->config->get('driver')=='mysqli') && ($this->config->get('ssl')==true)) {
            $connectionParams['driverOptions'] = ['flags' => MYSQLI_CLIENT_SSL];
        }

        $this->db = DriverManager::getConnection($connectionParams);
    }


    public function __get($property)
    // property getter
    {
        switch ($property) {
            case 'connection':
                return $this->db;
        }

        // if no match has been reached
        throw new \Exception(__CLASS__."::get: unknown property `$property`");
    }



}
