<?php

namespace WPStaging\Staging\Dto;








class ListableStagingSite
{
 
    public $cloneId;

 
    public $siteName;

 
    public $path;

 
    public $url;

 
    public $isNetworkClone;

 
    public $cloneName;

 
    public $directoryName;

 
    public $status;






    public $databaseName;






    public $databasePrefix;





    public $modifiedAt;





    public $health;





    public $urlToOpen;





    public $healthDiagnostics = [];





    public $permalinks = '';







    public $createdBy;
}
