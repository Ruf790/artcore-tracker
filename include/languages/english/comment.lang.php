<?php


if(!defined('IN_TRACKER'))
  die('Hacking attempt!');

// comment.php
$language['comment'] = array
(
	'nopost'				=>'You are not authorized to Post.  (<a href="messages.php">Read Inbox</a>).',
	'flood'					=>'Comment Flooding Not Allowed. Please wait {1} second(s) before posting another comment.',	
	'newcommentsub'			=>'New Comment on your torrent.',
	'newcommenttxt'			=>'You have received a comment on your torrent {1}',
	'addcomment'			=>'Add a new comment to: {1}',
	'order'					=>'<h2>Most recent comments, in reverse order</h2>',	
	'adit'					=>'Edit comment to: {1}',
	'delete'				=>'Delete comment',
	'confirm'				=>'You are about to delete a comment. Click {1}here</a> if you are sure.',
	'original'				=>'Original comment',
	'originalcontest'		=>'<h2>Original contents of comment #{1}</h2>',
	'back'					=>'Go back',
	'modnotice1'			=>'Moderator Message',
	'modnotice2'			=>'Activate the checkbox to remove this Moderator Message.',
	'insertcomment'			=>'Post a New Comment',
	'editcomment'			=>'Edit Comment',
	'floodcomment'	=>'comments',
	'closed'=>'Sorry this torrent has been closed for comment posting!',//Added v4.1
	
	'no_comment_permission' => 'You do not have permission to post comments. Contact staff if you believe this is a mistake.',

	// ── CommentDataHandler errors (include/datahandlers/comment.php) ──
	'commentdata_invalid_torrent' => 'This torrent does not exist.',
	'commentdata_invalid_comment' => 'Comment not found.',
	'commentdata_no_permission' => 'You do not have permission to comment. Contact staff if you believe this is a mistake.',
	'commentdata_closed' => 'Comments on this torrent are closed.',
	'commentdata_missing_message' => 'Please write a comment.',
	'commentdata_message_too_long' => 'The comment is too long: {1} characters at most, now {2}.',
	'commentdata_message_too_big' => 'The comment does not fit into the database: {1} bytes at most, now {2}.',
	'commentdata_flooding' => 'You can comment once every {1} s. Please wait {2} more s.',
	'commentdata_merge_min' => 'Select at least 2 comments.',
	'commentdata_merge_torrents' => 'The selected comments must belong to the same torrent.',
	'txt_too_long' => 'The comment is too long: {1} characters at most.',   // details.php?cerror=4
);
?>
