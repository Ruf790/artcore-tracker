<?php

if(!defined('IN_ANNOUNCE'))
{
	die('Hacking attempt!');
}

// announce.php
$l['invalidx']			=	 'Invalid: ';
$l['sqlerror']			=	 'Tracker SQL-Error: ';
$l['invalidagent']	=	 'You cannot use this agent!';
$l['antispam']		=	 'Minimum announce time (seconds): ';
$l['dlerror']			=	 'You have no permission to download this torrent!';
$l['werror']			=	 'Not authorized - Read the FAQ!';
$l['merror']			=	 'Not authorized (Read the FAQ!) - You are downloading your maximum number of allowed torrents:';
$l['conerror']			=	 'Your client is not connectable! Check your port configuration, ask an administrator or search the forums.';
$l['bannedclient']	=	 'This client is not allowed on this tracker. Please use another client (Read the FAQ).';
$l['hour']				=	 ' hour';
$l['registerfirst']	=	 'Register first: ';
$l['error']				=	 'Invalid: Passkey, Info Hash, Peer ID or PORT!';
$l['cerror']				=	 'Connection to the database failed!';
$l['tuerror']			=	 'Invalid Torrent or User Hash!';
$l['invalidport']		=	 'Change your port and try again. Banned Ports: 21, 22, 411, 412, 413, 6881, 6882, 6883, 6884, 6885, 6886, 6887, 6889, 1214, 6346, 6347, 4662, 6699, 65535';
$l['invalidip']			= 'Invalid User IP!';
$l['qerror1'] = 'Invalid User Account!';
$l['tu_passkey']		=	 'Invalid passkey. Download the .torrent file from the site again.';
$l['tu_disabled']		=	 'Your account is disabled (banned). Check your messages on the site.';
$l['tu_group']		=	 'Your account has an invalid user group. Contact the staff.';
$l['tu_torrent']		=	 'Torrent not registered on this tracker (deleted or re-uploaded).';
$l['maxleech']		=	 'You are already downloading this torrent from another client.';
$l['maxseedip']		=	 'You cannot seed this torrent from more than one client on the same IP.';
$l['maxpeers']		=	 'You are already using this torrent from {1} clients. Stop one of them first.';

?>