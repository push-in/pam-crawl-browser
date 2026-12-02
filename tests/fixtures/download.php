<?php
header('Content-Type: text/csv');
header('Content-Disposition: attachment; filename="report.csv"');
echo "id,name\n1,alpha\n2,beta\n";
