INSERT INTO wp_slim_stats
 (id,dt,dt_out,visit_id,ip,country,browser,browser_version,browser_type,platform,resource,referer,user_agent,fingerprint,vid_hash,screen_width,screen_height,language,content_type,content_id,author,category,utm_source,searchterms,username,notes,outbound_resource)
 SELECT k,ts,if(k%4=0,ts+35,0),v,if(v%101=0,concat('2001:db8::',hex(v%65536)),concat('198.18.',floor(v/256)%256,'.',v%256)),elt(1+v%5,'us','us','gb','de','ca'),
 elt(1+v%3,'Chrome','Safari','Firefox'),concat(112+v%23,'.0'),if(v%19=0,1,0),elt(1+v%4,'macos','ios','win10','android'),
 concat('/posts/',if(k%10<7,p%200,p%80000),'/',if(k%10=9,concat('?q=',k,'&source=',repeat('x',80)),'')),
 if(v%4=0,concat('https://ref.example.org/link/',v%500),null),
 concat('Mozilla/5.0 (',elt(1+v%4,'Macintosh','iPhone','Windows','Android'),') AppleWebKit/537.36 (KHTML, like Gecko) Version/',112+v%23,'.0 Safari/537.36'),
 if(v%7=0,null,md5(v%350000)),if(v%7=0,unhex(md5(v)),null),if(v%3,1920,390),if(v%3,1080,844),if(v%101=0,'fa','en'),case k%100 when 0 then 'feed' when 1 then '404' when 2 then 'search' when 3 then 'category' when 4 then 'tag' when 5 then 'download' else 'post' end,p%80000,
 if(k%5,'editor',null),if(k%100 in (3,4) or k%3=0,'1,2',null),if(v%13=0,'newsletter',null),if(k%100=2,concat('جستجو ',p%43),if(k%29=0,concat('query',p%43),null)),if(k%100=6 or k={end},'کاربر',if(v%31=0,'test',null)),if(k%100=6 or k={end},'loggedin:کاربر;user:کاربر',if(k%11=0,'fixture',null)),
 if(k%100=7,concat('https://outbound.example.test/',v%60,';;;https://outbound.example.test/درباره'),null)
 FROM (SELECT n+{start} k, floor((n+{start})/5)*5+least(3,(n+{start})%5) v, 1750000000+floor((n+{start})*31536000/{end}) ts, ((n+{start})*7919)%999983 p FROM ({nums}) seq) f ORDER BY k;
 INSERT INTO wp_slim_events(event_id,id,dt,type,event_description,notes) SELECT id,id,dt+1,1,'click',concat('event-',id%83) FROM wp_slim_stats WHERE id>{i} AND id<={stop} AND id%10<3;
