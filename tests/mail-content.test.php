<?php
declare(strict_types=1);
require __DIR__.'/../api/mail_content.php';
function site_base_url(): string { return 'https://example.test'; }
function mailer_render(string $value, array $contact): string { return strtr($value, ['{{prenom}}'=>$contact['firstName']]); }
function expect(bool $value,string $label): void { if (!$value) throw new RuntimeException($label); }
expect(mail_content_link('https://example.test/path?x=3&y=4'),'Valid HTTPS');
foreach (['javascript:alert(1)','data:text/html,test','https://user:pass@example.test','https://example.test/a b','//example.test'] as $url) expect(!mail_content_link($url),'Invalid link: '.$url);
$blocks=[['type'=>'text','text'=>"Bonjour {{prenom}}\n<script>"],['type'=>'image','id'=>str_repeat('a',32),'alt'=>'Photo "test"','link'=>'https://example.test/?x=1&y=2']];
$html=mail_content_html($blocks,['firstName'=>'<Alice>'],'https://example.test/unsubscribe');
expect(str_contains($html,'&lt;Alice&gt;')&&!str_contains($html,'<script>'),'Escaped text and contact name');
expect(str_contains($html,'src="https://example.test/api/mail_campaigns.php?action=image&amp;id='),'Image asset address');
expect(str_contains($html,'href="https://example.test/?x=1&amp;y=2"'),'Clickable image');
expect(str_contains($html,'href="https://example.test/unsubscribe"'),'Unsubscribe footer');
expect(str_contains(mail_content_plain($blocks,['firstName'=>'Alice']),'Photo "test"' . "\n" . 'https://example.test/?x=1&y=2'),'Plain text image alternative');
echo "Mail content: OK\n";
