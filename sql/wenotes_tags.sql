CREATE TABLE /*_*/wenotes_tags (
  wet_id varchar(32) NOT NULL,
  wet_tag varchar(64) NOT NULL,
  PRIMARY KEY (wet_id, wet_tag)
) /*$wgDBTableOptions*/;

CREATE INDEX /*i*/wet_tag ON /*_*/wenotes_tags (wet_tag);

